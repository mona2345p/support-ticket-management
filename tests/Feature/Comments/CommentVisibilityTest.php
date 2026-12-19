<?php

use App\Actions\AddTicketReply;
use App\Enums\CommentVisibility;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\User;
use App\Policies\TicketCommentPolicy;
use App\Support\Access\AccessContext;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    foreach (['Admin', 'Supervisor', 'Agent', 'Customer'] as $roleName) {
        Role::findOrCreate($roleName, 'web');
    }

    $this->makeActor = function (string $roleName, bool $active = true): User {
        $user = User::factory()->create(['active' => $active]);
        $user->assignRole($roleName);

        return $user;
    };

    $this->makeTicket = function (
        Customer $customer,
        Department $department,
        ?User $assignee = null
    ): Ticket {
        return Ticket::factory()->create([
            'customer_id' => $customer->id,
            'department_id' => $department->id,
            'assignee_user_id' => $assignee?->id,
            'created_by_user_id' => User::factory()->create(['active' => true])->id,
        ]);
    };

    $this->attachCustomerAccount = function (User $user, Customer $customer): void {
        $approver = User::factory()->create(['active' => true]);

        CustomerAccount::factory()->active($approver)->create([
            'user_id' => $user->id,
            'customer_id' => $customer->id,
        ]);
    };

    $this->makeReply = function (Ticket $ticket, User $author): TicketComment {
        return TicketComment::factory()->create([
            'ticket_id' => $ticket->id,
            'author_user_id' => $author->id,
            'visibility' => CommentVisibility::CustomerVisible,
        ]);
    };

    $this->makeInternalNote = function (Ticket $ticket, User $author): TicketComment {
        return TicketComment::factory()->internalNote()->create([
            'ticket_id' => $ticket->id,
            'author_user_id' => $author->id,
        ]);
    };

    $this->visibleCommentIds = function (User $user): array {
        return app(AccessContext::class, ['user' => $user])
            ->visibility()
            ->constrainTicketComments(TicketComment::withoutGlobalScopes())
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    };
});

it('allows a Customer to see customer-visible replies on their own ticket', function () {
    $customerUser = ($this->makeActor)('Customer');
    $customer = Customer::factory()->create();
    ($this->attachCustomerAccount)($customerUser, $customer);

    $ticket = ($this->makeTicket)($customer, Department::factory()->create());
    $reply = ($this->makeReply)($ticket, User::factory()->create(['active' => true]));

    $this->actingAs($customerUser);

    $policy = new TicketCommentPolicy;

    expect(($this->visibleCommentIds)($customerUser))
        ->toContain($reply->id)
        ->and(TicketComment::query()->whereKey($reply->id)->exists())->toBeTrue()
        ->and($policy->view($customerUser, $reply))->toBeTrue();
});

it('attributes a customer-visible reply to the authenticated Customer and timestamps it', function () {
    $customerUser = ($this->makeActor)('Customer');
    $customer = Customer::factory()->create();
    ($this->attachCustomerAccount)($customerUser, $customer);

    $ticket = ($this->makeTicket)($customer, Department::factory()->create());

    $this->actingAs($customerUser);

    $comment = app(AddTicketReply::class)->execute([
        'ticket_id' => $ticket->id,
        'body' => 'Here are the details you requested.',
    ], $customerUser);

    expect($comment)->toBeInstanceOf(TicketComment::class)
        ->and($comment->ticket_id)->toBe($ticket->id)
        ->and($comment->author_user_id)->toBe($customerUser->id)
        ->and($comment->visibility)->toBe(CommentVisibility::CustomerVisible)
        ->and($comment->created_at)->not->toBeNull();
});

it('denies a Customer access to internal notes on their own ticket', function () {
    $customerUser = ($this->makeActor)('Customer');
    $customer = Customer::factory()->create();
    ($this->attachCustomerAccount)($customerUser, $customer);

    $ticket = ($this->makeTicket)($customer, Department::factory()->create());
    $reply = ($this->makeReply)($ticket, User::factory()->create(['active' => true]));
    $internalNote = ($this->makeInternalNote)($ticket, User::factory()->create(['active' => true]));

    $this->actingAs($customerUser);

    $policy = new TicketCommentPolicy;

    expect(($this->visibleCommentIds)($customerUser))
        ->toContain($reply->id)
        ->not->toContain($internalNote->id)
        ->and(TicketComment::query()->whereKey($internalNote->id)->exists())->toBeFalse()
        ->and(TicketComment::query()->whereKey($internalNote->id)->value('body'))->toBeNull()
        ->and(TicketComment::query()->pluck('body'))->not->toContain($internalNote->body)
        ->and($ticket->ticketComments()->whereKey($internalNote->id)->exists())->toBeFalse()
        ->and(TicketComment::withoutGlobalScopes()->whereKey($internalNote->id)->exists())->toBeTrue()
        ->and($policy->view($customerUser, $internalNote))->toBeFalse();
});

it('does not disclose internal notes from another Customer ticket', function () {
    $customerUser = ($this->makeActor)('Customer');
    $customer = Customer::factory()->create();
    ($this->attachCustomerAccount)($customerUser, $customer);

    $otherCustomer = Customer::factory()->create();
    $otherTicket = ($this->makeTicket)($otherCustomer, Department::factory()->create());
    $internalNote = ($this->makeInternalNote)($otherTicket, User::factory()->create(['active' => true]));

    $this->actingAs($customerUser);

    $policy = new TicketCommentPolicy;

    expect(($this->visibleCommentIds)($customerUser))
        ->not->toContain($internalNote->id)
        ->and(TicketComment::query()->whereKey($internalNote->id)->exists())->toBeFalse()
        ->and(TicketComment::query()->whereKey($internalNote->id)->value('body'))->toBeNull()
        ->and(TicketComment::withoutGlobalScopes()->whereKey($internalNote->id)->exists())->toBeTrue()
        ->and($policy->view($customerUser, $internalNote))->toBeFalse();
});

it('allows authorized staff to see internal notes within their ticket scope', function (string $roleName) {
    $department = Department::factory()->create();
    $customer = Customer::factory()->create();
    $actor = ($this->makeActor)($roleName);

    if ($roleName === 'Supervisor') {
        $actor->departments()->attach($department);
    }

    $assignee = $roleName === 'Agent' ? $actor : null;

    $ticket = ($this->makeTicket)($customer, $department, $assignee);
    $reply = ($this->makeReply)($ticket, $actor);
    $internalNote = ($this->makeInternalNote)($ticket, $actor);

    $this->actingAs($actor);

    $policy = new TicketCommentPolicy;

    expect(($this->visibleCommentIds)($actor))
        ->toContain($reply->id, $internalNote->id)
        ->and(TicketComment::query()->whereKey($internalNote->id)->exists())->toBeTrue()
        ->and($policy->view($actor, $reply))->toBeTrue()
        ->and($policy->view($actor, $internalNote))->toBeTrue();
})->with([
    'Admin',
    'Supervisor',
    'Agent',
]);

it('denies staff access to comments outside their ticket visibility scope', function (string $roleName) {
    $visibleDepartment = Department::factory()->create();
    $hiddenDepartment = Department::factory()->create();
    $actor = ($this->makeActor)($roleName);
    $otherAgent = ($this->makeActor)('Agent');

    if ($roleName === 'Supervisor') {
        $actor->departments()->attach($visibleDepartment);
    }

    $hiddenTicket = ($this->makeTicket)(
        Customer::factory()->create(),
        $hiddenDepartment,
        $otherAgent
    );

    $reply = ($this->makeReply)($hiddenTicket, $otherAgent);
    $internalNote = ($this->makeInternalNote)($hiddenTicket, $otherAgent);

    $this->actingAs($actor);

    $policy = new TicketCommentPolicy;

    expect(($this->visibleCommentIds)($actor))
        ->not->toContain($reply->id, $internalNote->id)
        ->and(TicketComment::query()->whereKey($reply->id)->exists())->toBeFalse()
        ->and(TicketComment::query()->whereKey($internalNote->id)->exists())->toBeFalse()
        ->and($policy->view($actor, $reply))->toBeFalse()
        ->and($policy->view($actor, $internalNote))->toBeFalse();
})->with([
    'Supervisor',
    'Agent',
]);
