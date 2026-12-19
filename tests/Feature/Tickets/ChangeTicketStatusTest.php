<?php

use App\Actions\ChangeTicketStatus;
use App\Enums\TicketStatus;
use App\Events\TicketStatusChanged;
use App\Exceptions\TicketConcurrencyException;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\TicketActivity;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

function t044AllowedTransitions(): array
{
    return [
        'New to In Progress' => [TicketStatus::New, TicketStatus::InProgress],
        'New to Resolved' => [TicketStatus::New, TicketStatus::Resolved],
        'In Progress to Pending Response' => [TicketStatus::InProgress, TicketStatus::PendingResponse],
        'In Progress to Resolved' => [TicketStatus::InProgress, TicketStatus::Resolved],
        'Pending Response to In Progress' => [TicketStatus::PendingResponse, TicketStatus::InProgress],
        'Pending Response to Resolved' => [TicketStatus::PendingResponse, TicketStatus::Resolved],
        'Resolved to Closed' => [TicketStatus::Resolved, TicketStatus::Closed],
        'Resolved to In Progress' => [TicketStatus::Resolved, TicketStatus::InProgress],
        'Resolved to Pending Response' => [TicketStatus::Resolved, TicketStatus::PendingResponse],
        'Closed to In Progress' => [TicketStatus::Closed, TicketStatus::InProgress],
        'Closed to Pending Response' => [TicketStatus::Closed, TicketStatus::PendingResponse],
    ];
}

function t044InvalidTransitions(): array
{
    $allowed = [];

    foreach (t044AllowedTransitions() as [$from, $to]) {
        $allowed[$from->value.'|'.$to->value] = true;
    }

    $cases = [];

    foreach (TicketStatus::cases() as $from) {
        foreach (TicketStatus::cases() as $to) {
            if (isset($allowed[$from->value.'|'.$to->value])) {
                continue;
            }

            $cases[$from->value.' to '.$to->value] = [$from, $to];
        }
    }

    return $cases;
}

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
});

it('accepts every transition in the domain map for Admin', function (
    TicketStatus $from,
    TicketStatus $to
) {
    $admin = ($this->makeActor)('Admin');
    $ticket = ($this->makeTicket)(
        Customer::factory()->create(),
        Department::factory()->create(),
        null,
        $from
    );
    $originalVersion = $ticket->version;

    $this->actingAs($admin);

    $updated = app(ChangeTicketStatus::class)->execute([
        'ticket_id' => $ticket->id,
        'status' => $to->value,
        'expected_version' => $originalVersion,
    ], $admin);

    expect($updated->status)->toBe($to)
        ->and($updated->version)->toBe($originalVersion + 1)
        ->and(Ticket::withoutGlobalScopes()->findOrFail($ticket->id)->status)->toBe($to)
        ->and(TicketActivity::query()->where('ticket_id', $ticket->id)->count())->toBe(1);
})->with(t044AllowedTransitions());

it('rejects every transition outside the domain map for Admin', function (
    TicketStatus $from,
    TicketStatus $to
) {
    $admin = ($this->makeActor)('Admin');
    $ticket = ($this->makeTicket)(
        Customer::factory()->create(),
        Department::factory()->create(),
        null,
        $from
    );
    $originalVersion = $ticket->version;

    $this->actingAs($admin);

    expect(fn () => app(ChangeTicketStatus::class)->execute([
        'ticket_id' => $ticket->id,
        'status' => $to->value,
        'expected_version' => $originalVersion,
    ], $admin))->toThrow(ValidationException::class);

    $freshTicket = Ticket::withoutGlobalScopes()->findOrFail($ticket->id);

    expect($freshTicket->status)->toBe($from)
        ->and($freshTicket->version)->toBe($originalVersion)
        ->and(TicketActivity::query()->where('ticket_id', $ticket->id)->count())->toBe(0);
})->with(t044InvalidTransitions());

it('allows an Agent to resolve an assigned ticket without Supervisor approval', function (
    TicketStatus $from
) {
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

    expect($resolved->status)->toBe(TicketStatus::Resolved)
        ->and($resolved->version)->toBe(1)
        ->and(TicketActivity::query()->where('ticket_id', $ticket->id)->count())->toBe(1);
})->with([
    TicketStatus::New,
    TicketStatus::InProgress,
    TicketStatus::PendingResponse,
]);

it('allows an Agent to reopen an assigned resolved or closed ticket', function (
    TicketStatus $from,
    TicketStatus $to
) {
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

    expect($reopened->status)->toBe($to)
        ->and($reopened->version)->toBe(1)
        ->and(TicketActivity::query()->where('ticket_id', $ticket->id)->count())->toBe(1);
})->with([
    'resolved to in progress' => [TicketStatus::Resolved, TicketStatus::InProgress],
    'resolved to pending response' => [TicketStatus::Resolved, TicketStatus::PendingResponse],
    'closed to in progress' => [TicketStatus::Closed, TicketStatus::InProgress],
    'closed to pending response' => [TicketStatus::Closed, TicketStatus::PendingResponse],
]);

it('denies an Agent from closing a resolved assigned ticket', function () {
    $department = Department::factory()->create();
    $agent = ($this->makeAgent)($department);
    $ticket = ($this->makeTicket)(
        Customer::factory()->create(),
        $department,
        $agent,
        TicketStatus::Resolved
    );

    $this->actingAs($agent);

    expect(fn () => app(ChangeTicketStatus::class)->execute([
        'ticket_id' => $ticket->id,
        'status' => TicketStatus::Closed->value,
        'expected_version' => $ticket->version,
    ], $agent))->toThrow(AuthorizationException::class);

    expect(Ticket::withoutGlobalScopes()->findOrFail($ticket->id)->status)->toBe(TicketStatus::Resolved)
        ->and(Ticket::withoutGlobalScopes()->findOrFail($ticket->id)->version)->toBe($ticket->version)
        ->and(TicketActivity::query()->where('ticket_id', $ticket->id)->count())->toBe(0);
});

it('allows a Supervisor to change status within an assigned department', function () {
    $department = Department::factory()->create();
    $supervisor = ($this->makeActor)('Supervisor');
    $supervisor->departments()->attach($department);

    $ticket = ($this->makeTicket)(
        Customer::factory()->create(),
        $department,
        null,
        TicketStatus::New
    );

    $this->actingAs($supervisor);

    $updated = app(ChangeTicketStatus::class)->execute([
        'ticket_id' => $ticket->id,
        'status' => TicketStatus::InProgress->value,
        'expected_version' => $ticket->version,
    ], $supervisor);

    expect($updated->status)->toBe(TicketStatus::InProgress);
});

it('denies staff from changing status outside their ticket scope', function (string $roleName) {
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
        $otherAgent,
        TicketStatus::InProgress
    );

    $this->actingAs($actor);

    expect(fn () => app(ChangeTicketStatus::class)->execute([
        'ticket_id' => $ticket->id,
        'status' => TicketStatus::Resolved->value,
        'expected_version' => $ticket->version,
    ], $actor))->toThrow(AuthorizationException::class);

    expect(Ticket::withoutGlobalScopes()->findOrFail($ticket->id)->status)->toBe(TicketStatus::InProgress)
        ->and(TicketActivity::query()->where('ticket_id', $ticket->id)->count())->toBe(0);
})->with([
    'Supervisor',
    'Agent',
]);

it('denies a Customer from changing status on their own ticket', function () {
    $customerUser = ($this->makeActor)('Customer');
    $customer = Customer::factory()->create();
    ($this->attachCustomerAccount)($customerUser, $customer);

    $ticket = ($this->makeTicket)(
        $customer,
        Department::factory()->create(),
        null,
        TicketStatus::New
    );

    $this->actingAs($customerUser);

    expect(fn () => app(ChangeTicketStatus::class)->execute([
        'ticket_id' => $ticket->id,
        'status' => TicketStatus::InProgress->value,
        'expected_version' => $ticket->version,
    ], $customerUser))->toThrow(AuthorizationException::class);

    expect(Ticket::withoutGlobalScopes()->findOrFail($ticket->id)->status)->toBe(TicketStatus::New)
        ->and(TicketActivity::query()->where('ticket_id', $ticket->id)->count())->toBe(0);
});

it('rejects stale versions without overwriting the accepted change', function () {
    $admin = ($this->makeActor)('Admin');
    $ticket = ($this->makeTicket)(
        Customer::factory()->create(),
        Department::factory()->create(),
        null,
        TicketStatus::New
    );

    $ticket->forceFill([
        'status' => TicketStatus::InProgress,
        'version' => 1,
    ])->save();

    $this->actingAs($admin);

    expect(fn () => app(ChangeTicketStatus::class)->execute([
        'ticket_id' => $ticket->id,
        'status' => TicketStatus::Resolved->value,
        'expected_version' => 0,
    ], $admin))->toThrow(TicketConcurrencyException::class);

    $freshTicket = Ticket::withoutGlobalScopes()->findOrFail($ticket->id);

    expect($freshTicket->status)->toBe(TicketStatus::InProgress)
        ->and($freshTicket->version)->toBe(1)
        ->and(TicketActivity::query()->where('ticket_id', $ticket->id)->count())->toBe(0);
});

it('records status history and dispatches TicketStatusChanged', function () {
    Event::fake([TicketStatusChanged::class]);

    $admin = ($this->makeActor)('Admin');
    $department = Department::factory()->create();
    $agent = ($this->makeAgent)($department);
    $customer = Customer::factory()->create();
    $ticket = ($this->makeTicket)(
        $customer,
        $department,
        $agent,
        TicketStatus::New
    );

    $this->actingAs($admin);

    app(ChangeTicketStatus::class)->execute([
        'ticket_id' => $ticket->id,
        'status' => TicketStatus::InProgress->value,
        'expected_version' => $ticket->version,
    ], $admin);

    $activity = TicketActivity::query()
        ->where('ticket_id', $ticket->id)
        ->sole();

    expect($activity->event)->toBe('status_changed')
        ->and($activity->actor_user_id)->toBe($admin->id)
        ->and($activity->before)->toBe(['status' => TicketStatus::New->value])
        ->and($activity->after)->toBe(['status' => TicketStatus::InProgress->value])
        ->and($activity->created_at)->not->toBeNull();

    Event::assertDispatched(TicketStatusChanged::class, function (TicketStatusChanged $event) use (
        $ticket,
        $customer,
        $department,
        $agent,
        $admin
    ): bool {
        return $event->ticketId === $ticket->id
            && $event->customerId === $customer->id
            && $event->departmentId === $department->id
            && $event->assigneeUserId === $agent->id
            && $event->creatorUserId === $ticket->created_by_user_id
            && $event->previousStatus === TicketStatus::New
            && $event->newStatus === TicketStatus::InProgress
            && $event->actorUserId === $admin->id;
    });
});
