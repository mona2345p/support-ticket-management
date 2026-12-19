<?php

use App\Actions\AddAttachment;
use App\Actions\AddTicketReply;
use App\Actions\ChangeTicketStatus;
use App\Enums\CommentVisibility;
use App\Enums\TicketStatus;
use App\Models\Attachment;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\TicketActivity;
use App\Models\TicketComment;
use App\Models\User;
use App\Policies\AttachmentPolicy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Storage::fake('private');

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
        ?User $assignee = null,
        ?TicketStatus $status = null
    ): Ticket {
        $factory = Ticket::factory();

        if ($status !== null) {
            $factory = $factory->withStatus($status);
        }

        return $factory->create([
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

    $this->makeAssignedTicketForAnotherAgent = function (?TicketStatus $status = null): array {
        $department = Department::factory()->create();
        $agent = ($this->makeAgent)($department);
        $otherAgent = ($this->makeAgent)($department);
        $ticket = ($this->makeTicket)(
            Customer::factory()->create(),
            $department,
            $otherAgent,
            $status ?? TicketStatus::InProgress
        );

        return [$agent, $ticket];
    };
});

it('allows an Agent to add a customer-visible comment to an assigned ticket', function () {
    $department = Department::factory()->create();
    $agent = ($this->makeAgent)($department);
    $ticket = ($this->makeTicket)(
        Customer::factory()->create(),
        $department,
        $agent,
        TicketStatus::InProgress
    );

    $this->actingAs($agent);

    $comment = app(AddTicketReply::class)->execute([
        'ticket_id' => $ticket->id,
        'body' => 'The customer confirmed the workaround.',
    ], $agent);

    expect($comment)->toBeInstanceOf(TicketComment::class)
        ->and($comment->ticket_id)->toBe($ticket->id)
        ->and($comment->author_user_id)->toBe($agent->id)
        ->and($comment->visibility)->toBe(CommentVisibility::CustomerVisible)
        ->and($comment->created_at)->not->toBeNull()
        ->and($ticket->ticketComments()->whereKey($comment->id)->exists())->toBeTrue();
});

it('allows an Agent to attach an allowed file to an assigned ticket', function () {
    $department = Department::factory()->create();
    $agent = ($this->makeAgent)($department);
    $ticket = ($this->makeTicket)(
        Customer::factory()->create(),
        $department,
        $agent,
        TicketStatus::InProgress
    );

    $this->actingAs($agent);

    $attachment = app(AddAttachment::class)->execute([
        'file' => UploadedFile::fake()->image('evidence.png', 10, 10),
        'ticket_id' => $ticket->id,
    ], $agent);

    expect($attachment)->toBeInstanceOf(Attachment::class)
        ->and($attachment->ticket_id)->toBe($ticket->id)
        ->and($attachment->ticket_comment_id)->toBeNull()
        ->and($attachment->uploader_user_id)->toBe($agent->id)
        ->and($attachment->original_name)->toBe('evidence.png')
        ->and($attachment->mime_type)->toBe('image/png')
        ->and($attachment->size_bytes)->toBeGreaterThan(0)
        ->and($attachment->uploaded_at)->not->toBeNull()
        ->and($attachment->storage_key)->not->toBeEmpty()
        ->and($ticket->attachments()->whereKey($attachment->id)->exists())->toBeTrue();

    Storage::disk('private')->assertExists($attachment->storage_key);
});

it('links Agent attachments to comments and enforces parent comment visibility for Customers', function () {
    $department = Department::factory()->create();
    $customerUser = ($this->makeActor)('Customer');
    $customer = Customer::factory()->create();
    ($this->attachCustomerAccount)($customerUser, $customer);

    $agent = ($this->makeAgent)($department);
    $ticket = ($this->makeTicket)($customer, $department, $agent, TicketStatus::InProgress);

    $visibleComment = TicketComment::factory()->create([
        'ticket_id' => $ticket->id,
        'author_user_id' => $agent->id,
        'visibility' => CommentVisibility::CustomerVisible,
    ]);

    $internalNote = TicketComment::factory()->internalNote()->create([
        'ticket_id' => $ticket->id,
        'author_user_id' => $agent->id,
    ]);

    $this->actingAs($agent);

    $visibleAttachment = app(AddAttachment::class)->execute([
        'file' => UploadedFile::fake()->image('visible.png', 10, 10),
        'ticket_id' => $ticket->id,
        'ticket_comment_id' => $visibleComment->id,
    ], $agent);

    $internalAttachment = app(AddAttachment::class)->execute([
        'file' => UploadedFile::fake()->image('internal.png', 10, 10),
        'ticket_id' => $ticket->id,
        'ticket_comment_id' => $internalNote->id,
    ], $agent);

    $policy = new AttachmentPolicy;

    expect($visibleAttachment->ticket_comment_id)->toBe($visibleComment->id)
        ->and($internalAttachment->ticket_comment_id)->toBe($internalNote->id)
        ->and($policy->view($customerUser, $visibleAttachment))->toBeTrue()
        ->and($policy->view($customerUser, $internalAttachment))->toBeFalse();
});

it('allows an Agent to resolve an assigned ticket without Supervisor approval', function (TicketStatus $from) {
    $department = Department::factory()->create();
    $agent = ($this->makeAgent)($department);
    $ticket = ($this->makeTicket)(
        Customer::factory()->create(),
        $department,
        $agent,
        $from
    );

    $this->actingAs($agent);

    $resolved = app(ChangeTicketStatus::class)->execute([
        'ticket_id' => $ticket->id,
        'status' => TicketStatus::Resolved->value,
        'expected_version' => $ticket->version,
    ], $agent);

    $activity = TicketActivity::query()
        ->where('ticket_id', $ticket->id)
        ->latest('created_at')
        ->first();

    expect($resolved->status)->toBe(TicketStatus::Resolved)
        ->and(Ticket::query()->findOrFail($ticket->id)->status)->toBe(TicketStatus::Resolved)
        ->and($activity)->not->toBeNull()
        ->and($activity->actor_user_id)->toBe($agent->id)
        ->and($activity->created_at)->not->toBeNull();
})->with([
    TicketStatus::New,
    TicketStatus::InProgress,
    TicketStatus::PendingResponse,
]);

it('allows an Agent to reopen a resolved or closed ticket', function (TicketStatus $from, TicketStatus $to) {
    $department = Department::factory()->create();
    $agent = ($this->makeAgent)($department);
    $ticket = ($this->makeTicket)(
        Customer::factory()->create(),
        $department,
        $agent,
        $from
    );

    $this->actingAs($agent);

    $reopened = app(ChangeTicketStatus::class)->execute([
        'ticket_id' => $ticket->id,
        'status' => $to->value,
        'expected_version' => $ticket->version,
    ], $agent);

    $activity = TicketActivity::query()
        ->where('ticket_id', $ticket->id)
        ->latest('created_at')
        ->first();

    expect($reopened->status)->toBe($to)
        ->and(Ticket::query()->findOrFail($ticket->id)->status)->toBe($to)
        ->and($activity)->not->toBeNull()
        ->and($activity->actor_user_id)->toBe($agent->id)
        ->and($activity->created_at)->not->toBeNull();
})->with([
    'resolved to in progress' => [TicketStatus::Resolved, TicketStatus::InProgress],
    'resolved to pending response' => [TicketStatus::Resolved, TicketStatus::PendingResponse],
    'closed to in progress' => [TicketStatus::Closed, TicketStatus::InProgress],
    'closed to pending response' => [TicketStatus::Closed, TicketStatus::PendingResponse],
]);

it('denies an Agent from commenting on a ticket assigned to another Agent', function () {
    [$agent, $ticket] = ($this->makeAssignedTicketForAnotherAgent)();

    $this->actingAs($agent);

    expect(fn () => app(AddTicketReply::class)->execute([
        'ticket_id' => $ticket->id,
        'body' => 'This should not be allowed.',
    ], $agent))->toThrow(AuthorizationException::class);

    expect(TicketComment::withoutGlobalScopes()->where('ticket_id', $ticket->id)->count())->toBe(0);
});

it('denies an Agent from attaching a file to a ticket assigned to another Agent', function () {
    [$agent, $ticket] = ($this->makeAssignedTicketForAnotherAgent)();

    $this->actingAs($agent);

    $filesBefore = Storage::disk('private')->allFiles();

    expect(fn () => app(AddAttachment::class)->execute([
        'file' => UploadedFile::fake()->image('forbidden.png', 10, 10),
        'ticket_id' => $ticket->id,
    ], $agent))->toThrow(AuthorizationException::class);

    expect(Attachment::withoutGlobalScopes()->where('ticket_id', $ticket->id)->count())->toBe(0)
        ->and(Storage::disk('private')->allFiles())->toBe($filesBefore);
});

it('denies an Agent from changing the status of a ticket assigned to another Agent', function () {
    [$agent, $ticket] = ($this->makeAssignedTicketForAnotherAgent)(TicketStatus::InProgress);
    $originalStatus = $ticket->status;

    $this->actingAs($agent);

    expect(fn () => app(ChangeTicketStatus::class)->execute([
        'ticket_id' => $ticket->id,
        'status' => TicketStatus::Resolved->value,
        'expected_version' => $ticket->version,
    ], $agent))->toThrow(AuthorizationException::class);

    expect(Ticket::withoutGlobalScopes()->findOrFail($ticket->id)->status)->toBe($originalStatus)
        ->and(TicketActivity::query()->where('ticket_id', $ticket->id)->count())->toBe(0);
});
