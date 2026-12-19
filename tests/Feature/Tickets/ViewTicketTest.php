
<?php

use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\User;
use App\Policies\CustomerPolicy;
use App\Policies\TicketPolicy;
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
        ?User $assignee = null,
        ?User $creator = null,
        ?TicketStatus $status = null,
        ?TicketPriority $priority = null,
        ?string $dueDate = null
    ): Ticket {
        $creator ??= User::factory()->create(['active' => true]);

        $factory = Ticket::factory();

        if ($status !== null) {
            $factory = $factory->withStatus($status);
        }

        if ($priority !== null) {
            $factory = $factory->withPriority($priority);
        }

        $attributes = [
            'customer_id' => $customer->id,
            'department_id' => $department->id,
            'assignee_user_id' => $assignee?->id,
            'created_by_user_id' => $creator->id,
        ];

        if ($dueDate !== null) {
            $attributes['due_date'] = $dueDate;
        }

        return $factory->create($attributes);
    };

    $this->attachCustomerAccount = function (User $user, Customer $customer): void {
        $approver = User::factory()->create(['active' => true]);

        CustomerAccount::factory()->active($approver)->create([
            'user_id' => $user->id,
            'customer_id' => $customer->id,
        ]);
    };

    $this->visibleTicketIds = function (User $user): array {
        return app(AccessContext::class, ['user' => $user])
            ->visibility()
            ->constrainTickets(Ticket::query())
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    };
});

it('allows Admin to view all tickets', function () {
    $admin = ($this->makeActor)('Admin');

    $first = ($this->makeTicket)(
        Customer::factory()->create(),
        Department::factory()->create()
    );

    $second = ($this->makeTicket)(
        Customer::factory()->create(),
        Department::factory()->create()
    );

    $this->actingAs($admin);

    expect(($this->visibleTicketIds)($admin))
        ->toContain($first->id, $second->id)
        ->and((new TicketPolicy)->viewAny($admin))->toBeTrue()
        ->and((new TicketPolicy)->view($admin, $first))->toBeTrue();
});

it('limits Supervisor ticket visibility to assigned departments', function () {
    $supervisor = ($this->makeActor)('Supervisor');
    $assignedDepartment = Department::factory()->create();
    $otherDepartment = Department::factory()->create();

    $supervisor->departments()->attach($assignedDepartment);

    $visibleTicket = ($this->makeTicket)(
        Customer::factory()->create(),
        $assignedDepartment
    );

    $hiddenTicket = ($this->makeTicket)(
        Customer::factory()->create(),
        $otherDepartment
    );

    $this->actingAs($supervisor);

    expect(($this->visibleTicketIds)($supervisor))
        ->toContain($visibleTicket->id)
        ->not->toContain($hiddenTicket->id)
        ->and((new TicketPolicy)->view($supervisor, $visibleTicket))->toBeTrue()
        ->and((new TicketPolicy)->view($supervisor, $hiddenTicket))->toBeFalse();
});

it('limits Agent ticket visibility to tickets assigned to that Agent', function () {
    $agent = ($this->makeActor)('Agent');
    $otherAgent = ($this->makeActor)('Agent');
    $department = Department::factory()->create();

    $assignedTicket = ($this->makeTicket)(
        Customer::factory()->create(),
        $department,
        $agent
    );

    $otherTicket = ($this->makeTicket)(
        Customer::factory()->create(),
        $department,
        $otherAgent
    );

    $unassignedTicket = ($this->makeTicket)(
        Customer::factory()->create(),
        $department
    );

    $this->actingAs($agent);

    expect(($this->visibleTicketIds)($agent))
        ->toContain($assignedTicket->id)
        ->not->toContain($otherTicket->id, $unassignedTicket->id)
        ->and((new TicketPolicy)->view($agent, $assignedTicket))->toBeTrue()
        ->and((new TicketPolicy)->view($agent, $otherTicket))->toBeFalse();
});

it('limits Customer ticket visibility to their own customer record', function () {
    $customerUser = ($this->makeActor)('Customer');
    $otherCustomerUser = ($this->makeActor)('Customer');

    $customer = Customer::factory()->create();
    $otherCustomer = Customer::factory()->create();

    ($this->attachCustomerAccount)($customerUser, $customer);
    ($this->attachCustomerAccount)($otherCustomerUser, $otherCustomer);

    $ownTicket = ($this->makeTicket)(
        $customer,
        Department::factory()->create()
    );

    $otherTicket = ($this->makeTicket)(
        $otherCustomer,
        Department::factory()->create()
    );

    $this->actingAs($customerUser);

    expect(($this->visibleTicketIds)($customerUser))
        ->toContain($ownTicket->id)
        ->not->toContain($otherTicket->id)
        ->and((new TicketPolicy)->view($customerUser, $ownTicket))->toBeTrue()
        ->and((new TicketPolicy)->view($customerUser, $otherTicket))->toBeFalse();
});

it('allows Admin to view every customer record', function () {
    $admin = ($this->makeActor)('Admin');
    $firstCustomer = Customer::factory()->create();
    $secondCustomer = Customer::factory()->create();

    $policy = new CustomerPolicy;

    expect($policy->view($admin, $firstCustomer))->toBeTrue()
        ->and($policy->view($admin, $secondCustomer))->toBeTrue();
});

it('allows Supervisor to view a customer with a ticket in an assigned department only', function () {
    $supervisor = ($this->makeActor)('Supervisor');
    $assignedDepartment = Department::factory()->create();
    $otherDepartment = Department::factory()->create();

    $supervisor->departments()->attach($assignedDepartment);

    $visibleCustomer = Customer::factory()->create();
    $hiddenCustomer = Customer::factory()->create();

    ($this->makeTicket)($visibleCustomer, $assignedDepartment);
    ($this->makeTicket)($hiddenCustomer, $otherDepartment);

    $this->actingAs($supervisor);

    $policy = new CustomerPolicy;

    expect($policy->view($supervisor, $visibleCustomer))->toBeTrue()
        ->and($policy->view($supervisor, $hiddenCustomer))->toBeFalse();
});

it('allows Agent to view a customer only when a ticket is assigned to that Agent', function () {
    $agent = ($this->makeActor)('Agent');
    $otherAgent = ($this->makeActor)('Agent');
    $department = Department::factory()->create();

    $visibleCustomer = Customer::factory()->create();
    $hiddenCustomer = Customer::factory()->create();

    ($this->makeTicket)($visibleCustomer, $department, $agent);
    ($this->makeTicket)($hiddenCustomer, $department, $otherAgent);

    $this->actingAs($agent);

    $policy = new CustomerPolicy;

    expect($policy->view($agent, $visibleCustomer))->toBeTrue()
        ->and($policy->view($agent, $hiddenCustomer))->toBeFalse();
});

it('allows Customer to view only their own customer record', function () {
    $customerUser = ($this->makeActor)('Customer');
    $ownCustomer = Customer::factory()->create();
    $otherCustomer = Customer::factory()->create();

    ($this->attachCustomerAccount)($customerUser, $ownCustomer);

    $policy = new CustomerPolicy;

    expect($policy->view($customerUser, $ownCustomer))->toBeTrue()
        ->and($policy->view($customerUser, $otherCustomer))->toBeFalse();
});

it('denies ticket access to inactive staff', function () {
    $inactiveAdmin = ($this->makeActor)('Admin', false);

    $ticket = ($this->makeTicket)(
        Customer::factory()->create(),
        Department::factory()->create()
    );

    expect((new TicketPolicy)->viewAny($inactiveAdmin))->toBeFalse()
        ->and((new TicketPolicy)->view($inactiveAdmin, $ticket))->toBeFalse();
});

it('denies Customer access when the customer account is not active', function () {
    $customerUser = ($this->makeActor)('Customer');
    $customer = Customer::factory()->create();

    CustomerAccount::factory()->pending()->create([
        'user_id' => $customerUser->id,
        'customer_id' => $customer->id,
    ]);

    $ticket = ($this->makeTicket)(
        $customer,
        Department::factory()->create()
    );

    expect((new TicketPolicy)->viewAny($customerUser))->toBeFalse()
        ->and((new TicketPolicy)->view($customerUser, $ticket))->toBeFalse();
});

it('shows status, priority, due date, and assignee to an authorized viewer', function () {
    $admin = ($this->makeActor)('Admin');
    $assignee = ($this->makeActor)('Agent');
    $dueDate = now()->addDays(5)->toDateString();

    $ticket = ($this->makeTicket)(
        Customer::factory()->create(),
        Department::factory()->create(),
        $assignee,
        null,
        TicketStatus::InProgress,
        TicketPriority::Urgent,
        $dueDate
    );

    $this->actingAs($admin);

    $viewed = Ticket::query()->findOrFail($ticket->id);

    expect((new TicketPolicy)->view($admin, $viewed))->toBeTrue()
        ->and($viewed->status)->toBe(TicketStatus::InProgress)
        ->and($viewed->priority)->toBe(TicketPriority::Urgent)
        ->and($viewed->due_date?->toDateString())->toBe($dueDate)
        ->and($viewed->assignee?->is($assignee))->toBeTrue();
});

it('shows role-permitted customer details to each authorized role', function () {
    $admin = ($this->makeActor)('Admin');
    $supervisor = ($this->makeActor)('Supervisor');
    $agent = ($this->makeActor)('Agent');
    $customerUser = ($this->makeActor)('Customer');

    $department = Department::factory()->create();
    $supervisor->departments()->attach($department);

    $customer = Customer::factory()->create([
        'name' => 'Northwind Traders',
        'contact_identity' => 'ops@northwind.test',
        'contact_details' => [
            'email' => 'ops@northwind.test',
            'phone' => '+15550002222',
        ],
    ]);

    ($this->attachCustomerAccount)($customerUser, $customer);

    $ticket = ($this->makeTicket)($customer, $department, $agent);

    foreach ([$admin, $supervisor, $agent, $customerUser] as $viewer) {
        $this->actingAs($viewer);

        $viewed = Ticket::query()->findOrFail($ticket->id);

        expect((new CustomerPolicy)->view($viewer, $viewed->customer))->toBeTrue()
            ->and($viewed->customer->name)->toBe('Northwind Traders')
            ->and($viewed->customer->contact_identity)->toBe('ops@northwind.test')
            ->and($viewed->customer->contact_details)->toBe([
                'email' => 'ops@northwind.test',
                'phone' => '+15550002222',
            ]);
    }
});
