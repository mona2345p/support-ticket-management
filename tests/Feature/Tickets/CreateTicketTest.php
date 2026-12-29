
<?php

use App\Actions\CreateTicket;
use App\Enums\TicketStatus;
use App\Events\TicketAssigned;
use App\Events\TicketCreated;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\TicketActivity;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    Permission::findOrCreate('create-ticket', 'web');

    foreach (['Admin', 'Supervisor', 'Agent', 'Customer'] as $roleName) {
        $role = Role::findOrCreate($roleName, 'web');
        $role->givePermissionTo('create-ticket');
    }

    $this->makeActor = function (string $roleName): User {
        $user = User::factory()->create();
        $user->assignRole($roleName);

        return $user;
    };

    $this->makeActiveCustomer = function (?User $user = null): array {
        $user ??= User::factory()->create();
        $approver = User::factory()->create();
        $customer = Customer::factory()->create();

        CustomerAccount::factory()->active($approver)->create([
            'user_id' => $user->id,
            'customer_id' => $customer->id,
        ]);

        return [$customer, $user];
    };

    $this->ticketData = function (
        Customer $customer,
        Department $department
    ): array {
        return [
            'title' => 'Cannot access my account',
            'description' => 'The customer cannot log in.',
            'customer_id' => $customer->id,
            'department_id' => $department->id,
            'priority' => 'Medium',
            'due_date' => now()->addDays(3)->toDateString(),
        ];
    };
});

it('allows Admin to create a ticket for an active customer', function () {
    $admin = ($this->makeActor)('Admin');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();

    $ticket = app(CreateTicket::class)->execute(
        ($this->ticketData)($customer, $department),
        $admin
    );

    expect($ticket)->toBeInstanceOf(Ticket::class)
        ->and($ticket->customer_id)->toBe($customer->id)
        ->and($ticket->created_by_user_id)->toBe($admin->id)
        ->and($ticket->status)->toBe(TicketStatus::New)
        ->and($ticket->version)->toBe(0);
});

it('allows Admin to create a ticket with In Progress initial status and an eligible Agent', function () {
    $admin = ($this->makeActor)('Admin');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();
    $assignee = ($this->makeActor)('Agent');
    $assignee->departments()->attach($department);

    $data = ($this->ticketData)($customer, $department);
    $data['status'] = 'In Progress';
    $data['assignee_user_id'] = $assignee->id;

    $ticket = app(CreateTicket::class)->execute($data, $admin);

    expect($ticket->status)->toBe(TicketStatus::InProgress)
        ->and($ticket->assignee_user_id)->toBe($assignee->id);
});

it('allows Supervisor to create the first ticket for an active customer in an assigned department', function () {
    $supervisor = ($this->makeActor)('Supervisor');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();

    $supervisor->departments()->attach($department);

    expect($customer->tickets()->count())->toBe(0);

    $ticket = app(CreateTicket::class)->execute(
        ($this->ticketData)($customer, $department),
        $supervisor
    );

    expect($ticket->customer_id)->toBe($customer->id)
        ->and(
            Ticket::withoutGlobalScopes()
                ->where('customer_id', $customer->id)
                ->count()
        )->toBe(1);
});

it('allows Supervisor to create a ticket with In Progress initial status and an eligible Agent', function () {
    $supervisor = ($this->makeActor)('Supervisor');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();
    $assignee = ($this->makeActor)('Agent');
    $assignee->departments()->attach($department);
    $supervisor->departments()->attach($department);

    $data = ($this->ticketData)($customer, $department);
    $data['status'] = 'In Progress';
    $data['assignee_user_id'] = $assignee->id;

    $ticket = app(CreateTicket::class)->execute($data, $supervisor);

    expect($ticket->status)->toBe(TicketStatus::InProgress)
        ->and($ticket->assignee_user_id)->toBe($assignee->id);
});

it('rejects Supervisor creation outside assigned departments', function () {
    $supervisor = ($this->makeActor)('Supervisor');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();

    $this->expectException(AuthorizationException::class);

    app(CreateTicket::class)->execute(
        ($this->ticketData)($customer, $department),
        $supervisor
    );
});

it('allows Agent to create an unassigned ticket', function () {
    $agent = ($this->makeActor)('Agent');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();

    $agent->departments()->attach($department);

    $existingTicket = Ticket::factory()
        ->for($customer, 'customer')
        ->for($department, 'department')
        ->assignedTo($agent)
        ->create();

    $ticket = app(CreateTicket::class)->execute(
        ($this->ticketData)($customer, $department),
        $agent
    );

    expect($ticket->assignee_user_id)->toBeNull()
        ->and($ticket->created_by_user_id)->toBe($agent->id)
        ->and($existingTicket->customer_id)->toBe($customer->id);
});

it('rejects Agent-supplied assignee', function () {
    $agent = ($this->makeActor)('Agent');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();

    $agent->departments()->attach($department);

    $existingTicket = Ticket::factory()
        ->for($customer, 'customer')
        ->for($department, 'department')
        ->assignedTo($agent)
        ->create();

    $data = ($this->ticketData)($customer, $department);
    $data['assignee_user_id'] = $agent->id;

    expect(fn () => app(CreateTicket::class)->execute($data, $agent))
        ->toThrow(AuthorizationException::class);

    expect(
        Ticket::withoutGlobalScopes()
            ->where('customer_id', $customer->id)
            ->where('id', '!=', $existingTicket->id)
            ->count()
    )->toBe(0);
});

it('allows Customer to create a ticket only for themselves with New status', function () {
    $customerUser = ($this->makeActor)('Customer');
    [$customer] = ($this->makeActiveCustomer)($customerUser);
    $department = Department::factory()->create();

    $data = ($this->ticketData)($customer, $department);
    $data['status'] = 'In Progress';

    $ticket = app(CreateTicket::class)->execute($data, $customerUser);

    expect($ticket->customer_id)->toBe($customer->id)
        ->and($ticket->created_by_user_id)->toBe($customerUser->id)
        ->and($ticket->status)->toBe(TicketStatus::New)
        ->and($ticket->assignee_user_id)->toBeNull()
        ->and($ticket->version)->toBe(0);
});

it('rejects Customer creation for another customer', function () {
    $customerUser = ($this->makeActor)('Customer');
    ($this->makeActiveCustomer)($customerUser);
    [$anotherCustomer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();

    $this->expectException(AuthorizationException::class);

    app(CreateTicket::class)->execute(
        ($this->ticketData)($anotherCustomer, $department),
        $customerUser
    );
});

it('rejects missing required fields', function () {
    $admin = ($this->makeActor)('Admin');

    $this->expectException(ValidationException::class);

    app(CreateTicket::class)->execute([], $admin);
});

it('rejects each required field when missing', function (string $field) {
    $admin = ($this->makeActor)('Admin');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();

    $data = ($this->ticketData)($customer, $department);
    unset($data[$field]);

    try {
        app(CreateTicket::class)->execute($data, $admin);
        $this->fail("Expected ValidationException for missing {$field}.");
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey($field);
    }
})->with([
    'title',
    'description',
    'customer_id',
    'department_id',
    'priority',
    'due_date',
]);

it('rejects a due date in the past', function () {
    $admin = ($this->makeActor)('Admin');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();

    $data = ($this->ticketData)($customer, $department);
    $data['due_date'] = now()->subDay()->toDateString();

    $this->expectException(ValidationException::class);

    app(CreateTicket::class)->execute($data, $admin);
});

it('rejects an invalid staff initial status', function () {
    $admin = ($this->makeActor)('Admin');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();

    $data = ($this->ticketData)($customer, $department);
    $data['status'] = 'Resolved';

    $this->expectException(ValidationException::class);

    app(CreateTicket::class)->execute($data, $admin);
});

it('rejects In Progress creation without an assignee', function (string $roleName) {
    Event::fake([TicketCreated::class, TicketAssigned::class]);

    $actor = ($this->makeActor)($roleName);
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();

    if ($roleName !== 'Admin') {
        $actor->departments()->attach($department);
    }

    $data = ($this->ticketData)($customer, $department);
    $data['status'] = 'In Progress';

    expect(fn () => app(CreateTicket::class)->execute($data, $actor))
        ->toThrow(ValidationException::class, 'A ticket needs an assigned Agent to start as In Progress.');

    expect(Ticket::withoutGlobalScopes()->count())->toBe(0)
        ->and(TicketActivity::query()->count())->toBe(0);

    Event::assertNotDispatched(TicketCreated::class);
    Event::assertNotDispatched(TicketAssigned::class);
})->with(['Admin', 'Supervisor', 'Agent']);

it('rejects In Progress creation with an ineligible assignee', function (string $roleName, string $problem) {
    $actor = ($this->makeActor)($roleName);
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();

    if ($roleName === 'Supervisor') {
        $actor->departments()->attach($department);
    }

    $assignee = ($this->makeActor)($problem === 'not an Agent' ? 'Supervisor' : 'Agent');
    $assignee->forceFill(['active' => $problem !== 'inactive'])->save();
    $assignee->departments()->attach(
        $problem === 'other department' ? Department::factory()->create() : $department
    );

    $data = ($this->ticketData)($customer, $department);
    $data['status'] = 'In Progress';
    $data['assignee_user_id'] = $assignee->id;

    expect(fn () => app(CreateTicket::class)->execute($data, $actor))
        ->toThrow(ValidationException::class, 'Choose an active Agent assigned to this department.');

    expect(Ticket::withoutGlobalScopes()->count())->toBe(0);
})->with(['Admin', 'Supervisor'])->with(['inactive', 'not an Agent', 'other department']);

it('rejects In Progress creation by an Agent who supplies an assignee', function () {
    $agent = ($this->makeActor)('Agent');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();
    $agent->departments()->attach($department);

    $data = ($this->ticketData)($customer, $department);
    $data['status'] = 'In Progress';
    $data['assignee_user_id'] = $agent->id;

    expect(fn () => app(CreateTicket::class)->execute($data, $agent))
        ->toThrow(AuthorizationException::class);

    expect(Ticket::withoutGlobalScopes()->count())->toBe(0);
});

it('rejects forbidden initial statuses for staff roles', function (string $roleName, string $status) {
    $actor = ($this->makeActor)($roleName);
    $department = Department::factory()->create();
    [$customer] = ($this->makeActiveCustomer)();

    if (in_array($roleName, ['Supervisor', 'Agent'], true)) {
        $actor->departments()->attach($department);
    }

    if ($roleName === 'Agent') {
        Ticket::factory()->for($customer, 'customer')->for($department, 'department')->assignedTo($actor)->create();
    }

    $data = ($this->ticketData)($customer, $department);
    $data['status'] = $status;

    expect(fn () => app(CreateTicket::class)->execute($data, $actor))
        ->toThrow(ValidationException::class);
})->with([
    ['Admin', 'Pending Response'],
    ['Admin', 'Resolved'],
    ['Admin', 'Closed'],
    ['Supervisor', 'Pending Response'],
    ['Supervisor', 'Resolved'],
    ['Supervisor', 'Closed'],
    ['Agent', 'Pending Response'],
    ['Agent', 'Resolved'],
    ['Agent', 'Closed'],
]);

it('coerces Customer-supplied non-New status to New', function (string $status) {
    $customerUser = ($this->makeActor)('Customer');
    [$customer] = ($this->makeActiveCustomer)($customerUser);
    $department = Department::factory()->create();

    $data = ($this->ticketData)($customer, $department);
    $data['status'] = $status;

    $ticket = app(CreateTicket::class)->execute($data, $customerUser);

    expect($ticket->status)->toBe(TicketStatus::New)
        ->and($ticket->customer_id)->toBe($customer->id)
        ->and($ticket->created_by_user_id)->toBe($customerUser->id);
})->with([
    'In Progress',
    'Pending Response',
    'Resolved',
    'Closed',
]);

it('rejects a pending customer account', function () {
    $admin = ($this->makeActor)('Admin');
    $customerUser = User::factory()->create();
    $customer = Customer::factory()->create();

    CustomerAccount::factory()->pending()->create([
        'user_id' => $customerUser->id,
        'customer_id' => $customer->id,
    ]);

    $department = Department::factory()->create();

    $this->expectException(AuthorizationException::class);

    app(CreateTicket::class)->execute(
        ($this->ticketData)($customer, $department),
        $admin
    );
});

it('records a creation activity', function () {
    $admin = ($this->makeActor)('Admin');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();

    $ticket = app(CreateTicket::class)->execute(
        ($this->ticketData)($customer, $department),
        $admin
    );

    expect(
        TicketActivity::query()
            ->where('ticket_id', $ticket->id)
            ->where('actor_user_id', $admin->id)
            ->exists()
    )->toBeTrue();
});

it('records creation activity snapshot with exactly one row', function () {
    $admin = ($this->makeActor)('Admin');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();
    $assignee = ($this->makeActor)('Agent');
    $assignee->departments()->attach($department);

    $data = ($this->ticketData)($customer, $department);
    $data['status'] = 'In Progress';
    $data['assignee_user_id'] = $assignee->id;
    $data['priority'] = 'High';

    $ticket = app(CreateTicket::class)->execute($data, $admin);

    $activities = TicketActivity::query()->where('ticket_id', $ticket->id)->get();

    expect($activities)->toHaveCount(1);

    $activity = $activities->first();

    expect($activity->event)->toBe('created')
        ->and($activity->actor_user_id)->toBe($admin->id)
        ->and($activity->before)->toBeNull()
        ->and($activity->after)->toBe([
            'status' => TicketStatus::InProgress->value,
            'priority' => $ticket->priority->value,
            'customer_id' => $customer->id,
            'department_id' => $department->id,
        ]);
});

it('dispatches TicketCreated with payload for unassigned creation and does not dispatch TicketAssigned', function () {
    Event::fake([TicketCreated::class, TicketAssigned::class]);

    $admin = ($this->makeActor)('Admin');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();

    $ticket = app(CreateTicket::class)->execute(
        ($this->ticketData)($customer, $department),
        $admin
    );

    Event::assertDispatched(TicketCreated::class, function (TicketCreated $event) use ($ticket, $customer, $department, $admin): bool {
        return $event->ticketId === $ticket->id
            && $event->customerId === $customer->id
            && $event->departmentId === $department->id
            && $event->creatorUserId === $admin->id
            && $event->priority === $ticket->priority;
    });
    Event::assertNotDispatched(TicketAssigned::class);
});

it('dispatches TicketAssigned with payload for authorized Admin assignment on create', function () {
    Event::fake([TicketCreated::class, TicketAssigned::class]);

    $admin = ($this->makeActor)('Admin');
    $assignee = ($this->makeActor)('Agent');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();
    $assignee->departments()->attach($department);

    $data = ($this->ticketData)($customer, $department);
    $data['assignee_user_id'] = $assignee->id;

    $ticket = app(CreateTicket::class)->execute($data, $admin);

    expect($ticket->assignee_user_id)->toBe($assignee->id);

    Event::assertDispatched(TicketAssigned::class, function (TicketAssigned $event) use ($ticket, $department, $assignee, $admin): bool {
        return $event->ticketId === $ticket->id
            && $event->departmentId === $department->id
            && $event->assigneeUserId === $assignee->id
            && $event->actorUserId === $admin->id;
    });
    Event::assertDispatched(TicketCreated::class);
});

it('allows Supervisor to create a ticket assigned to a valid Agent in the target department', function () {
    Event::fake([TicketCreated::class, TicketAssigned::class]);

    $supervisor = ($this->makeActor)('Supervisor');
    $assignee = ($this->makeActor)('Agent');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();

    $supervisor->departments()->attach($department);
    $assignee->departments()->attach($department);

    $data = ($this->ticketData)($customer, $department);
    $data['assignee_user_id'] = $assignee->id;

    $ticket = app(CreateTicket::class)->execute($data, $supervisor);

    expect($ticket)->toBeInstanceOf(Ticket::class)
        ->and($ticket->customer_id)->toBe($customer->id)
        ->and($ticket->department_id)->toBe($department->id)
        ->and($ticket->assignee_user_id)->toBe($assignee->id)
        ->and($ticket->status)->toBe(TicketStatus::New)
        ->and($ticket->version)->toBe(0);

    Event::assertDispatched(TicketAssigned::class, function (TicketAssigned $event) use ($ticket, $department, $assignee, $supervisor): bool {
        return $event->ticketId === $ticket->id
            && $event->departmentId === $department->id
            && $event->assigneeUserId === $assignee->id
            && $event->actorUserId === $supervisor->id;
    });
});
it('allows Agent to create an unassigned ticket for an existing Active customer with no prior ticket assigned to this Agent', function () {
    $agent = ($this->makeActor)('Agent');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();
    $agent->departments()->attach($department);

    $otherAgent = ($this->makeActor)('Agent');
    $otherAgent->departments()->attach($department);

    Ticket::factory()
        ->for($customer, 'customer')
        ->for($department, 'department')
        ->assignedTo($otherAgent)
        ->create();

    $ticket = app(CreateTicket::class)->execute(
        ($this->ticketData)($customer, $department),
        $agent
    );

    expect($ticket->assignee_user_id)->toBeNull()
        ->and($ticket->created_by_user_id)->toBe($agent->id)
        ->and($ticket->customer_id)->toBe($customer->id)
        ->and($ticket->status)->toBe(TicketStatus::New);
});

it('allows Agent to create an unassigned ticket for an existing Active customer who has never had any ticket before', function () {
    $agent = ($this->makeActor)('Agent');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();
    $agent->departments()->attach($department);

    expect(Ticket::withoutGlobalScopes()->where('customer_id', $customer->id)->count())->toBe(0);

    $ticket = app(CreateTicket::class)->execute(
        ($this->ticketData)($customer, $department),
        $agent
    );

    expect($ticket)->toBeInstanceOf(Ticket::class)
        ->and($ticket->customer_id)->toBe($customer->id)
        ->and($ticket->department_id)->toBe($department->id)
        ->and($ticket->assignee_user_id)->toBeNull()
        ->and($ticket->status)->toBe(TicketStatus::New)
        ->and($ticket->version)->toBe(0);
});

it('rejects Agent creation for a customer outside their visibility scope', function () {
    $agent = ($this->makeActor)('Agent');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();
    $authorizedDepartment = Department::factory()->create();

    $agent->departments()->attach($authorizedDepartment);

    $this->expectException(AuthorizationException::class);

    app(CreateTicket::class)->execute(
        ($this->ticketData)($customer, $department),
        $agent
    );
});
