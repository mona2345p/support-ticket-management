<?php

use App\Actions\AssignTicket;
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
    $department = Department::factory()->create();
    $ticket = ($this->makeTicket)(
        Customer::factory()->create(),
        $department,
        ($this->makeAgent)($department),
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

it('denies an Agent from reopening an assigned resolved or closed ticket', function (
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

    expect(fn () => app(ChangeTicketStatus::class)->execute([
        'ticket_id' => $ticket->id,
        'status' => $to->value,
        'expected_version' => $ticket->version,
    ], $agent))->toThrow(AuthorizationException::class);

    $freshTicket = Ticket::withoutGlobalScopes()->findOrFail($ticket->id);

    expect($freshTicket->status)->toBe($from)
        ->and($freshTicket->version)->toBe(0)
        ->and(TicketActivity::query()->where('ticket_id', $ticket->id)->count())->toBe(0);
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

it('allows a Supervisor to close a resolved ticket within an assigned department', function () {
    $department = Department::factory()->create();
    $supervisor = ($this->makeActor)('Supervisor');
    $supervisor->departments()->attach($department);

    $ticket = ($this->makeTicket)(
        Customer::factory()->create(),
        $department,
        null,
        TicketStatus::Resolved
    );

    $this->actingAs($supervisor);

    $updated = app(ChangeTicketStatus::class)->execute([
        'ticket_id' => $ticket->id,
        'status' => TicketStatus::Closed->value,
        'expected_version' => $ticket->version,
    ], $supervisor);

    expect($updated->status)->toBe(TicketStatus::Closed);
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

it('rejects moving an unassigned ticket to In Progress', function (string $roleName, TicketStatus $from) {
    Event::fake([TicketStatusChanged::class]);

    $department = Department::factory()->create();
    $actor = ($this->makeActor)($roleName);

    if ($roleName === 'Supervisor') {
        $actor->departments()->attach($department);
    }

    $ticket = ($this->makeTicket)(Customer::factory()->create(), $department, null, $from);

    $this->actingAs($actor);

    expect(fn () => app(ChangeTicketStatus::class)->execute([
        'ticket_id' => $ticket->id,
        'status' => TicketStatus::InProgress->value,
        'expected_version' => $ticket->version,
    ], $actor))->toThrow(ValidationException::class, 'Assign an Agent before moving this ticket to In Progress.');

    $freshTicket = Ticket::withoutGlobalScopes()->findOrFail($ticket->id);

    expect($freshTicket->status)->toBe($from)
        ->and($freshTicket->version)->toBe(0)
        ->and(TicketActivity::query()->where('ticket_id', $ticket->id)->count())->toBe(0)
        ->and(app(ChangeTicketStatus::class)->allowedTargetStatuses($ticket, $actor))
        ->not->toContain(TicketStatus::InProgress->value);

    Event::assertNotDispatched(TicketStatusChanged::class);
})->with([
    'Admin from New' => ['Admin', TicketStatus::New],
    'Admin from Pending Response' => ['Admin', TicketStatus::PendingResponse],
    'Admin from Resolved' => ['Admin', TicketStatus::Resolved],
    'Admin from Closed' => ['Admin', TicketStatus::Closed],
    'Supervisor from Resolved' => ['Supervisor', TicketStatus::Resolved],
    'Supervisor from Closed' => ['Supervisor', TicketStatus::Closed],
]);

it('allows reopening an unassigned ticket to Pending Response', function (string $roleName, TicketStatus $from) {
    $department = Department::factory()->create();
    $actor = ($this->makeActor)($roleName);

    if ($roleName === 'Supervisor') {
        $actor->departments()->attach($department);
    }

    $ticket = ($this->makeTicket)(Customer::factory()->create(), $department, null, $from);

    $this->actingAs($actor);

    $reopened = app(ChangeTicketStatus::class)->execute([
        'ticket_id' => $ticket->id,
        'status' => TicketStatus::PendingResponse->value,
        'expected_version' => $ticket->version,
    ], $actor);

    expect($reopened->status)->toBe(TicketStatus::PendingResponse)
        ->and($reopened->assignee_user_id)->toBeNull();
})->with(['Admin', 'Supervisor'])->with([TicketStatus::Resolved, TicketStatus::Closed]);

it('allows only the assigned Agent, not the Supervisor, to progress a ticket', function (
    TicketStatus $from,
    TicketStatus $to
) {
    $department = Department::factory()->create();
    $agent = ($this->makeAgent)($department);
    $supervisor = ($this->makeActor)('Supervisor');
    $supervisor->departments()->attach($department);
    $ticket = ($this->makeTicket)(Customer::factory()->create(), $department, $agent, $from);
    $attributes = [
        'ticket_id' => $ticket->id,
        'status' => $to->value,
        'expected_version' => $ticket->version,
    ];

    $this->actingAs($supervisor);

    expect(fn () => app(ChangeTicketStatus::class)->execute($attributes, $supervisor))
        ->toThrow(AuthorizationException::class)
        ->and(app(ChangeTicketStatus::class)->allowedTargetStatuses($ticket, $supervisor))->toBe([])
        ->and(TicketActivity::query()->where('ticket_id', $ticket->id)->count())->toBe(0);

    $this->actingAs($agent);

    expect(app(ChangeTicketStatus::class)->allowedTargetStatuses($ticket, $agent))->toContain($to->value)
        ->and(app(ChangeTicketStatus::class)->execute($attributes, $agent)->status)->toBe($to);
})->with(array_slice(t044AllowedTransitions(), 0, 6));

it('allows a Supervisor to close and reopen only within assigned departments', function (
    TicketStatus $from,
    TicketStatus $to
) {
    $department = Department::factory()->create();
    $agent = ($this->makeAgent)($department);
    $supervisor = ($this->makeActor)('Supervisor');
    $supervisor->departments()->attach($department);
    $outsideSupervisor = ($this->makeActor)('Supervisor');
    $outsideSupervisor->departments()->attach(Department::factory()->create());
    $ticket = ($this->makeTicket)(Customer::factory()->create(), $department, $agent, $from);
    $attributes = [
        'ticket_id' => $ticket->id,
        'status' => $to->value,
        'expected_version' => $ticket->version,
    ];

    $this->actingAs($outsideSupervisor);

    expect(fn () => app(ChangeTicketStatus::class)->execute($attributes, $outsideSupervisor))
        ->toThrow(AuthorizationException::class);

    $this->actingAs($supervisor);

    expect(app(ChangeTicketStatus::class)->execute($attributes, $supervisor)->status)->toBe($to);
})->with(array_slice(t044AllowedTransitions(), 6));

it('moves progression rights to the new Agent on reassignment', function () {
    $department = Department::factory()->create();
    $admin = ($this->makeActor)('Admin');
    $previousAgent = ($this->makeAgent)($department);
    $newAgent = ($this->makeAgent)($department);
    $ticket = ($this->makeTicket)(Customer::factory()->create(), $department, $previousAgent, TicketStatus::New);

    $this->actingAs($admin);

    $ticket = app(AssignTicket::class)->execute([
        'ticket_id' => $ticket->id,
        'assignee_user_id' => $newAgent->id,
        'expected_version' => $ticket->version,
    ], $admin);
    $attributes = [
        'ticket_id' => $ticket->id,
        'status' => TicketStatus::InProgress->value,
        'expected_version' => $ticket->version,
    ];

    $this->actingAs($previousAgent);

    expect(fn () => app(ChangeTicketStatus::class)->execute($attributes, $previousAgent))
        ->toThrow(AuthorizationException::class);

    $this->actingAs($newAgent);

    expect(app(ChangeTicketStatus::class)->execute($attributes, $newAgent)->status)->toBe(TicketStatus::InProgress);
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
