<?php

use App\Actions\CreateTicket;
use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Events\TicketAssigned;
use App\Events\TicketCreated;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\TicketActivity;
use App\Models\User;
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

    $this->ticketData = function (Customer $customer, Department $department): array {
        return [
            'title' => 'Cannot access my account',
            'description' => 'The customer cannot log in.',
            'customer_id' => $customer->id,
            'department_id' => $department->id,
            'priority' => TicketPriority::Medium->value,
            'due_date' => now()->addDay()->toDateString(),
        ];
    };
});

it('accepts required fields with a valid department selection', function () {
    Event::fake([TicketCreated::class, TicketAssigned::class]);

    $admin = ($this->makeActor)('Admin');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();

    $ticket = app(CreateTicket::class)->execute(
        ($this->ticketData)($customer, $department),
        $admin
    );

    expect($ticket)->toBeInstanceOf(Ticket::class)
        ->and($ticket->department_id)->toBe($department->id)
        ->and($ticket->status)->toBe(TicketStatus::New)
        ->and($ticket->priority)->toBe(TicketPriority::Medium)
        ->and($ticket->due_date?->toDateString())->toBe(now()->addDay()->toDateString());
});

it('rejects missing required ticket fields with actionable field errors and no partial changes', function (string $field) {
    Event::fake([TicketCreated::class, TicketAssigned::class]);

    $admin = ($this->makeActor)('Admin');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();

    $data = ($this->ticketData)($customer, $department);
    unset($data[$field]);

    try {
        app(CreateTicket::class)->execute($data, $admin);
        $this->fail("Expected ValidationException for missing {$field}.");
    } catch (ValidationException $e) {
        $message = (string) collect($e->errors()[$field] ?? [])->first();

        expect($e->errors())->toHaveKey($field)
            ->and($message)->not->toBe('')
            ->and(strtolower($message))->toContain('required');
    }

    expect(Ticket::withoutGlobalScopes()->count())->toBe(0)
        ->and(TicketActivity::query()->count())->toBe(0);

    Event::assertNotDispatched(TicketCreated::class);
    Event::assertNotDispatched(TicketAssigned::class);
})->with([
    'title',
    'description',
    'customer_id',
    'department_id',
    'priority',
    'due_date',
]);

it('rejects empty or whitespace required text fields with actionable field errors and no partial changes', function (string $field, string $value) {
    Event::fake([TicketCreated::class, TicketAssigned::class]);

    $admin = ($this->makeActor)('Admin');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();

    $data = ($this->ticketData)($customer, $department);
    $data[$field] = $value;

    try {
        app(CreateTicket::class)->execute($data, $admin);
        $this->fail("Expected ValidationException for empty {$field}.");
    } catch (ValidationException $e) {
        $message = (string) collect($e->errors()[$field] ?? [])->first();

        expect($e->errors())->toHaveKey($field)
            ->and($message)->not->toBe('')
            ->and(strtolower($message))->toContain('required');
    }

    expect(Ticket::withoutGlobalScopes()->count())->toBe(0)
        ->and(TicketActivity::query()->count())->toBe(0);

    Event::assertNotDispatched(TicketCreated::class);
    Event::assertNotDispatched(TicketAssigned::class);
})->with([
    'empty title' => ['title', ''],
    'whitespace title' => ['title', '   '],
    'empty description' => ['description', ''],
    'whitespace description' => ['description', " \n\t "],
]);

it('rejects invalid or nonexistent customer selection with actionable field errors and no partial changes', function (mixed $customerId) {
    Event::fake([TicketCreated::class, TicketAssigned::class]);

    $admin = ($this->makeActor)('Admin');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();

    $data = ($this->ticketData)($customer, $department);
    $data['customer_id'] = $customerId;

    try {
        app(CreateTicket::class)->execute($data, $admin);
        $this->fail('Expected ValidationException for invalid customer selection.');
    } catch (ValidationException $e) {
        $message = (string) collect($e->errors()['customer_id'] ?? [])->first();

        expect($e->errors())->toHaveKey('customer_id')
            ->and($message)->not->toBe('')
            ->and(strtolower($message))->toMatch('/invalid|selected|exist|integer/');
    }

    expect(Ticket::withoutGlobalScopes()->count())->toBe(0)
        ->and(TicketActivity::query()->count())->toBe(0);

    Event::assertNotDispatched(TicketCreated::class);
    Event::assertNotDispatched(TicketAssigned::class);
})->with([
    'nonexistent customer' => [999999],
    'non-numeric customer' => ['not-a-customer'],
]);

it('rejects invalid department selection and persists no partial changes', function (mixed $departmentId) {
    Event::fake([TicketCreated::class, TicketAssigned::class]);

    $admin = ($this->makeActor)('Admin');
    [$customer] = ($this->makeActiveCustomer)();
    Department::factory()->create();

    $data = ($this->ticketData)($customer, Department::factory()->make(['id' => 999999]));
    $data['department_id'] = $departmentId;

    try {
        app(CreateTicket::class)->execute($data, $admin);
        $this->fail('Expected ValidationException for invalid department selection.');
    } catch (ValidationException $e) {
        $message = (string) collect($e->errors()['department_id'] ?? [])->first();

        expect($e->errors())->toHaveKey('department_id')
            ->and($message)->not->toBe('')
            ->and(strtolower($message))->toMatch('/invalid|selected|exist|integer/');
    }

    expect(Ticket::withoutGlobalScopes()->count())->toBe(0)
        ->and(TicketActivity::query()->count())->toBe(0);

    Event::assertNotDispatched(TicketCreated::class);
})->with([
    'nonexistent department' => [999999],
    'non-numeric department' => ['not-a-department'],
]);

it('rejects inactive or unavailable department selection and persists no partial changes', function () {
    Event::fake([TicketCreated::class, TicketAssigned::class]);

    $admin = ($this->makeActor)('Admin');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();
    $departmentId = $department->id;
    $department->delete();

    $data = ($this->ticketData)($customer, Department::factory()->make(['id' => $departmentId]));
    $data['department_id'] = $departmentId;

    try {
        app(CreateTicket::class)->execute($data, $admin);
        $this->fail('Expected ValidationException for inactive or unavailable department selection.');
    } catch (ValidationException $e) {
        $message = (string) collect($e->errors()['department_id'] ?? [])->first();

        expect($e->errors())->toHaveKey('department_id')
            ->and($message)->not->toBe('')
            ->and(strtolower($message))->toMatch('/invalid|selected|exist|integer/');
    }

    expect(Ticket::withoutGlobalScopes()->count())->toBe(0)
        ->and(TicketActivity::query()->count())->toBe(0);

    Event::assertNotDispatched(TicketCreated::class);
});

it('accepts all valid priority values', function (string $priority) {
    Event::fake([TicketCreated::class, TicketAssigned::class]);

    $admin = ($this->makeActor)('Admin');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();

    $data = ($this->ticketData)($customer, $department);
    $data['priority'] = $priority;

    $ticket = app(CreateTicket::class)->execute($data, $admin);

    expect($ticket->priority->value)->toBe($priority);
})->with([
    TicketPriority::Low->value,
    TicketPriority::Medium->value,
    TicketPriority::High->value,
    TicketPriority::Urgent->value,
]);

it('rejects invalid priority values with actionable field errors and no partial changes', function (mixed $priority) {
    Event::fake([TicketCreated::class, TicketAssigned::class]);

    $admin = ($this->makeActor)('Admin');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();

    $data = ($this->ticketData)($customer, $department);
    $data['priority'] = $priority;

    try {
        app(CreateTicket::class)->execute($data, $admin);
        $this->fail('Expected ValidationException for invalid priority.');
    } catch (ValidationException $e) {
        $message = (string) collect($e->errors()['priority'] ?? [])->first();

        expect($e->errors())->toHaveKey('priority')
            ->and($message)->not->toBe('')
            ->and(strtolower($message))->toMatch('/invalid|selected/');
    }

    expect(Ticket::withoutGlobalScopes()->count())->toBe(0)
        ->and(TicketActivity::query()->count())->toBe(0);

    Event::assertNotDispatched(TicketCreated::class);
})->with([
    'unknown string' => ['Critical'],
    'numeric value' => [1],
    'wrong case' => ['medium'],
]);

it('accepts valid staff initial statuses', function (string $status, TicketStatus $expected) {
    Event::fake([TicketCreated::class, TicketAssigned::class]);

    $admin = ($this->makeActor)('Admin');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();

    $data = ($this->ticketData)($customer, $department);
    $data['status'] = $status;

    if ($expected === TicketStatus::InProgress) {
        $agent = ($this->makeActor)('Agent');
        $agent->departments()->attach($department);
        $data['assignee_user_id'] = $agent->id;
    }

    $ticket = app(CreateTicket::class)->execute($data, $admin);

    expect($ticket->status)->toBe($expected);
})->with([
    'new' => [TicketStatus::New->value, TicketStatus::New],
    'in progress' => [TicketStatus::InProgress->value, TicketStatus::InProgress],
]);

it('rejects invalid or disallowed staff initial statuses with actionable field errors and no partial changes', function (string $status) {
    Event::fake([TicketCreated::class, TicketAssigned::class]);

    $admin = ($this->makeActor)('Admin');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();

    $data = ($this->ticketData)($customer, $department);
    $data['status'] = $status;

    try {
        app(CreateTicket::class)->execute($data, $admin);
        $this->fail("Expected ValidationException for invalid staff status [{$status}].");
    } catch (ValidationException $e) {
        $message = (string) collect($e->errors()['status'] ?? [])->first();

        expect($e->errors())->toHaveKey('status')
            ->and($message)->not->toBe('')
            ->and($message)->toContain('New or In Progress');
    }

    expect(Ticket::withoutGlobalScopes()->count())->toBe(0)
        ->and(TicketActivity::query()->count())->toBe(0);

    Event::assertNotDispatched(TicketCreated::class);
})->with([
    TicketStatus::PendingResponse->value,
    TicketStatus::Resolved->value,
    TicketStatus::Closed->value,
    'Unknown',
]);

it('rejects scheduling dates that are missing, invalid, or in the past with actionable field errors and no partial changes', function (mixed $dueDate, string $expectedMessageFragment) {
    Event::fake([TicketCreated::class, TicketAssigned::class]);

    $admin = ($this->makeActor)('Admin');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();

    $data = ($this->ticketData)($customer, $department);
    $data['due_date'] = $dueDate;

    try {
        app(CreateTicket::class)->execute($data, $admin);
        $this->fail('Expected ValidationException for invalid due date.');
    } catch (ValidationException $e) {
        $message = (string) collect($e->errors()['due_date'] ?? [])->first();

        expect($e->errors())->toHaveKey('due_date')
            ->and($message)->not->toBe('')
            ->and(strtolower($message))->toContain($expectedMessageFragment);
    }

    expect(Ticket::withoutGlobalScopes()->count())->toBe(0)
        ->and(TicketActivity::query()->count())->toBe(0);

    Event::assertNotDispatched(TicketCreated::class);
})->with([
    'missing' => [null, 'required'],
    'invalid format' => ['not-a-date', 'date'],
    'impossible date' => ['2026-02-31', 'date'],
    'past date' => [now()->subDay()->toDateString(), 'after or equal'],
]);

it('accepts a due date scheduled for today', function () {
    Event::fake([TicketCreated::class, TicketAssigned::class]);

    $admin = ($this->makeActor)('Admin');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();

    $data = ($this->ticketData)($customer, $department);
    $data['due_date'] = now()->toDateString();

    $ticket = app(CreateTicket::class)->execute($data, $admin);

    expect($ticket->due_date?->toDateString())->toBe(now()->toDateString());
});

it('forces customer-created tickets to start as New regardless of submitted status', function (string $submittedStatus) {
    Event::fake([TicketCreated::class, TicketAssigned::class]);

    $customerUser = ($this->makeActor)('Customer');
    [$customer] = ($this->makeActiveCustomer)($customerUser);
    $department = Department::factory()->create();

    $data = ($this->ticketData)($customer, $department);
    $data['status'] = $submittedStatus;

    $ticket = app(CreateTicket::class)->execute($data, $customerUser);

    expect($ticket->status)->toBe(TicketStatus::New)
        ->and($ticket->customer_id)->toBe($customer->id)
        ->and($ticket->created_by_user_id)->toBe($customerUser->id)
        ->and($ticket->assignee_user_id)->toBeNull();
})->with([
    TicketStatus::New->value,
    TicketStatus::InProgress->value,
    TicketStatus::PendingResponse->value,
    TicketStatus::Resolved->value,
    TicketStatus::Closed->value,
]);
