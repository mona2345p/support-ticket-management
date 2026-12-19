<?php

use App\Actions\AddInternalNote;
use App\Enums\CommentVisibility;
use App\Events\CustomerVisibleReplyAdded;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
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

    $this->makeAgent = function (Department $department): User {
        $agent = ($this->makeActor)('Agent');
        $agent->departments()->attach($department);

        return $agent;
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
});

it('allows authorized staff to add an internal note', function (string $roleName) {
    $department = Department::factory()->create();
    $actor = ($this->makeActor)($roleName);

    if ($roleName === 'Supervisor') {
        $actor->departments()->attach($department);
    }

    $assignee = $roleName === 'Agent' ? $actor : null;

    $ticket = ($this->makeTicket)(
        Customer::factory()->create(),
        $department,
        $assignee
    );

    $this->actingAs($actor);

    $note = app(AddInternalNote::class)->execute([
        'ticket_id' => $ticket->id,
        'body' => 'Internal diagnosis for the support team.',
    ], $actor);

    expect($note)->toBeInstanceOf(TicketComment::class)
        ->and($note->ticket_id)->toBe($ticket->id)
        ->and($note->author_user_id)->toBe($actor->id)
        ->and($note->visibility)->toBe(CommentVisibility::InternalNote)
        ->and($note->body)->toBe('Internal diagnosis for the support team.')
        ->and($note->created_at)->not->toBeNull()
        ->and(TicketComment::withoutGlobalScopes()->whereKey($note->id)->exists())->toBeTrue()
        ->and($ticket->ticketComments()->whereKey($note->id)->exists())->toBeTrue();
})->with([
    'Admin',
    'Supervisor',
    'Agent',
]);

it('denies a Customer from adding an internal note to their own ticket', function () {
    $customerUser = ($this->makeActor)('Customer');
    $customer = Customer::factory()->create();
    ($this->attachCustomerAccount)($customerUser, $customer);

    $ticket = ($this->makeTicket)(
        $customer,
        Department::factory()->create()
    );

    $this->actingAs($customerUser);

    expect(fn () => app(AddInternalNote::class)->execute([
        'ticket_id' => $ticket->id,
        'body' => 'Customer should not be able to create this note.',
    ], $customerUser))->toThrow(AuthorizationException::class);

    expect(TicketComment::withoutGlobalScopes()
        ->where('ticket_id', $ticket->id)
        ->count())->toBe(0);
});

it('denies staff from adding an internal note outside their ticket scope', function (string $roleName) {
    $visibleDepartment = Department::factory()->create();
    $hiddenDepartment = Department::factory()->create();
    $actor = ($this->makeActor)($roleName);
    $otherAgent = ($this->makeAgent)($hiddenDepartment);

    if ($roleName === 'Supervisor') {
        $actor->departments()->attach($visibleDepartment);
    }

    $ticket = ($this->makeTicket)(
        Customer::factory()->create(),
        $hiddenDepartment,
        $otherAgent
    );

    $this->actingAs($actor);

    expect(fn () => app(AddInternalNote::class)->execute([
        'ticket_id' => $ticket->id,
        'body' => 'This note must not be created outside the staff scope.',
    ], $actor))->toThrow(AuthorizationException::class);

    expect(TicketComment::withoutGlobalScopes()
        ->where('ticket_id', $ticket->id)
        ->count())->toBe(0);
})->with([
    'Supervisor',
    'Agent',
]);

it('does not expose internal notes through customer-visible payloads or notifications', function () {
    Event::fake([CustomerVisibleReplyAdded::class]);
    Notification::fake();

    $customerUser = ($this->makeActor)('Customer');
    $customer = Customer::factory()->create();
    ($this->attachCustomerAccount)($customerUser, $customer);

    $department = Department::factory()->create();
    $agent = ($this->makeAgent)($department);
    $ticket = ($this->makeTicket)($customer, $department, $agent);

    $this->actingAs($agent);

    $note = app(AddInternalNote::class)->execute([
        'ticket_id' => $ticket->id,
        'body' => 'Sensitive internal note.',
    ], $agent);

    Event::assertNotDispatched(CustomerVisibleReplyAdded::class);
    Notification::assertNothingSent();

    $this->actingAs($customerUser);

    expect(TicketComment::query()->whereKey($note->id)->exists())->toBeFalse()
        ->and(TicketComment::query()->whereKey($note->id)->value('body'))->toBeNull()
        ->and(TicketComment::query()->pluck('body'))->not->toContain('Sensitive internal note.')
        ->and($ticket->ticketComments()->whereKey($note->id)->exists())->toBeFalse()
        ->and(TicketComment::withoutGlobalScopes()->whereKey($note->id)->exists())->toBeTrue();
});
