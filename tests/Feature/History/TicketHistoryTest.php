<?php

use App\Actions\AssignTicket;
use App\Actions\ChangeTicketStatus;
use App\Actions\CreateTicket;
use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Events\TicketAssigned;
use App\Events\TicketCreated;
use App\Events\TicketStatusChanged;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\TicketActivity;
use App\Models\User;
use App\Policies\TicketPolicy;
use App\Support\Access\AccessContext;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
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

    $this->makeActor = function (string $roleName, bool $active = true): User {
        $user = User::factory()->create(['active' => $active]);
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

    $this->makeAgent = function (Department $department): User {
        $agent = ($this->makeActor)('Agent');
        $agent->departments()->attach($department);

        return $agent->fresh();
    };
});

it('records creation and subsequent meaningful changes with actor action timestamp and before after values', function () {
    $admin = ($this->makeActor)('Admin');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();
    $agent = ($this->makeAgent)($department);

    $createdAt = now()->startOfMinute();
    $this->travelTo($createdAt);

    $ticket = app(CreateTicket::class)->execute([
        'title' => 'VPN issue',
        'description' => 'Cannot connect.',
        'customer_id' => $customer->id,
        'department_id' => $department->id,
        'priority' => TicketPriority::High->value,
        'due_date' => now()->addDay()->toDateString(),
        'status' => TicketStatus::New->value,
    ], $admin);

    $this->travelTo($createdAt->copy()->addMinute());

    $ticket = app(AssignTicket::class)->execute([
        'ticket_id' => $ticket->id,
        'assignee_user_id' => $agent->id,
        'expected_version' => $ticket->version,
    ], $admin);

    $this->travelTo($createdAt->copy()->addMinutes(2));

    app(ChangeTicketStatus::class)->execute([
        'ticket_id' => $ticket->id,
        'status' => TicketStatus::InProgress->value,
        'expected_version' => $ticket->version,
    ], $agent);

    $activities = TicketActivity::query()
        ->where('ticket_id', $ticket->id)
        ->orderBy('id')
        ->get();

    expect($activities)->toHaveCount(3);

    $creation = $activities[0];
    expect($creation->ticket_id)->toBe($ticket->id)
        ->and($creation->actor_user_id)->toBe($admin->id)
        ->and($creation->event)->toBe('created')
        ->and($creation->before)->toBeNull()
        ->and($creation->after)->toBe([
            'status' => TicketStatus::New->value,
            'priority' => TicketPriority::High->value,
            'customer_id' => $customer->id,
            'department_id' => $department->id,
        ])
        ->and($creation->created_at?->toDateTimeString())->toBe($createdAt->toDateTimeString());

    $assignment = $activities[1];
    expect($assignment->ticket_id)->toBe($ticket->id)
        ->and($assignment->actor_user_id)->toBe($admin->id)
        ->and($assignment->event)->toBe('assignment_changed')
        ->and($assignment->before)->toBe(['assignee_user_id' => null])
        ->and($assignment->after)->toBe(['assignee_user_id' => $agent->id])
        ->and($assignment->created_at?->toDateTimeString())->toBe($createdAt->copy()->addMinute()->toDateTimeString());

    $statusChange = $activities[2];
    expect($statusChange->ticket_id)->toBe($ticket->id)
        ->and($statusChange->actor_user_id)->toBe($agent->id)
        ->and($statusChange->event)->toBe('status_changed')
        ->and($statusChange->before)->toBe(['status' => TicketStatus::New->value])
        ->and($statusChange->after)->toBe(['status' => TicketStatus::InProgress->value])
        ->and($statusChange->created_at?->toDateTimeString())->toBe($createdAt->copy()->addMinutes(2)->toDateTimeString());
});

it('keeps history chronological and associated with the correct ticket only', function () {
    $admin = ($this->makeActor)('Admin');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();
    $agent = ($this->makeAgent)($department);

    $ticketA = Ticket::factory()->for($customer)->for($department)->createdBy($admin)->create([
        'status' => TicketStatus::New,
    ]);
    $ticketB = Ticket::factory()->for($customer)->for($department)->createdBy($admin)->assignedTo($agent)->create([
        'status' => TicketStatus::New,
    ]);

    $t1 = now()->startOfMinute();
    $this->travelTo($t1);
    app(AssignTicket::class)->execute([
        'ticket_id' => $ticketA->id,
        'assignee_user_id' => $agent->id,
        'expected_version' => $ticketA->version,
    ], $admin);

    $this->travelTo($t1->copy()->addMinute());
    app(ChangeTicketStatus::class)->execute([
        'ticket_id' => $ticketB->id,
        'status' => TicketStatus::InProgress->value,
        'expected_version' => $ticketB->version,
    ], $admin);

    $this->travelTo($t1->copy()->addMinutes(2));
    $ticketA->refresh();
    app(ChangeTicketStatus::class)->execute([
        'ticket_id' => $ticketA->id,
        'status' => TicketStatus::InProgress->value,
        'expected_version' => $ticketA->version,
    ], $agent);

    $ticketAHistory = TicketActivity::query()
        ->where('ticket_id', $ticketA->id)
        ->orderBy('created_at')
        ->orderBy('id')
        ->get();

    $ticketBHistory = TicketActivity::query()
        ->where('ticket_id', $ticketB->id)
        ->orderBy('created_at')
        ->orderBy('id')
        ->get();

    expect($ticketAHistory)->toHaveCount(2)
        ->and($ticketAHistory->pluck('event')->all())->toBe(['assignment_changed', 'status_changed'])
        ->and($ticketAHistory->pluck('ticket_id')->unique()->all())->toBe([$ticketA->id])
        ->and($ticketAHistory[0]->created_at?->lte($ticketAHistory[1]->created_at))->toBeTrue();

    expect($ticketBHistory)->toHaveCount(1)
        ->and($ticketBHistory->first()->event)->toBe('status_changed')
        ->and($ticketBHistory->first()->ticket_id)->toBe($ticketB->id);

    expect(TicketActivity::query()->where('ticket_id', $ticketA->id)->where('ticket_id', '!=', $ticketA->id)->count())->toBe(0);
});

it('denies unauthorized users access to another ticket history', function () {
    $departmentA = Department::factory()->create();
    $departmentB = Department::factory()->create();

    $agentA = ($this->makeAgent)($departmentA);
    $agentB = ($this->makeAgent)($departmentB);

    $customerOwner = User::factory()->create();
    $customerOwner->assignRole('Customer');
    $approver = User::factory()->create();
    $customer = Customer::factory()->create();
    CustomerAccount::factory()->active($approver)->create([
        'user_id' => $customerOwner->id,
        'customer_id' => $customer->id,
    ]);
    $customerUser = $customerOwner;

    $otherCustomerUser = User::factory()->create();
    $otherCustomerUser->assignRole('Customer');
    $approver2 = User::factory()->create();
    $otherCustomer = Customer::factory()->create();
    CustomerAccount::factory()->active($approver2)->create([
        'user_id' => $otherCustomerUser->id,
        'customer_id' => $otherCustomer->id,
    ]);

    $ticket = Ticket::factory()->for($customer)->for($departmentA)->createdBy(User::factory()->create())->create([
        'assignee_user_id' => $agentA->id,
        'status' => TicketStatus::New,
    ]);

    TicketActivity::factory()->create([
        'ticket_id' => $ticket->id,
        'actor_user_id' => $agentA->id,
        'event' => 'status_changed',
        'before' => ['status' => TicketStatus::New->value],
        'after' => ['status' => TicketStatus::InProgress->value],
    ]);

    $policy = new TicketPolicy;

    expect($policy->viewHistory($agentA, $ticket))->toBeTrue()
        ->and($policy->viewHistory($agentB, $ticket))->toBeFalse()
        ->and($policy->viewHistory($customerUser, $ticket))->toBeTrue()
        ->and($policy->viewHistory($otherCustomerUser, $ticket))->toBeFalse();

    $agentBContext = new AccessContext($agentB);
    $otherCustomerContext = new AccessContext($otherCustomerUser);

    expect($agentBContext->visibility()->canViewTicket($ticket))->toBeFalse()
        ->and($otherCustomerContext->visibility()->canViewTicket($ticket))->toBeFalse();
});

it('dispatches required ticket events only after successful committed changes and never on failed actions', function () {
    $admin = ($this->makeActor)('Admin');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();
    $agent = ($this->makeAgent)($department);

    expect(TicketCreated::class)->toImplement(ShouldDispatchAfterCommit::class)
        ->and(TicketAssigned::class)->toImplement(ShouldDispatchAfterCommit::class)
        ->and(TicketStatusChanged::class)->toImplement(ShouldDispatchAfterCommit::class);

    Event::fake([TicketCreated::class, TicketAssigned::class, TicketStatusChanged::class]);

    $ticket = app(CreateTicket::class)->execute([
        'title' => 'Email issue',
        'description' => 'Cannot send mail.',
        'customer_id' => $customer->id,
        'department_id' => $department->id,
        'priority' => TicketPriority::Medium->value,
        'due_date' => now()->addDay()->toDateString(),
    ], $admin);

    Event::assertDispatchedTimes(TicketCreated::class, 1);
    Event::assertNotDispatched(TicketAssigned::class);
    Event::assertNotDispatched(TicketStatusChanged::class);
    expect(TicketActivity::query()->where('ticket_id', $ticket->id)->count())->toBe(1);

    $ticket = app(AssignTicket::class)->execute([
        'ticket_id' => $ticket->id,
        'assignee_user_id' => $agent->id,
        'expected_version' => $ticket->version,
    ], $admin);

    Event::assertDispatchedTimes(TicketAssigned::class, 1);

    app(ChangeTicketStatus::class)->execute([
        'ticket_id' => $ticket->id,
        'status' => TicketStatus::InProgress->value,
        'expected_version' => $ticket->version,
    ], $agent);

    Event::assertDispatchedTimes(TicketStatusChanged::class, 1);
    expect(TicketActivity::query()->where('ticket_id', $ticket->id)->count())->toBe(3);

    Event::fake([TicketCreated::class, TicketAssigned::class, TicketStatusChanged::class]);

    try {
        app(CreateTicket::class)->execute([
            'title' => 'Broken',
            'description' => 'Missing due date',
            'customer_id' => $customer->id,
            'department_id' => $department->id,
            'priority' => TicketPriority::Low->value,
        ], $admin);
        $this->fail('Expected validation exception.');
    } catch (ValidationException) {
    }

    try {
        app(AssignTicket::class)->execute([
            'ticket_id' => $ticket->id,
            'assignee_user_id' => $agent->id,
            'expected_version' => 999,
        ], $admin);
        $this->fail('Expected concurrency exception.');
    } catch (Throwable) {
    }

    try {
        app(ChangeTicketStatus::class)->execute([
            'ticket_id' => $ticket->id,
            'status' => TicketStatus::Closed->value,
            'expected_version' => $ticket->fresh()->version,
        ], $agent);
        $this->fail('Expected invalid transition/authorization exception.');
    } catch (Throwable) {
    }

    Event::assertNotDispatched(TicketCreated::class);
    Event::assertNotDispatched(TicketAssigned::class);
    Event::assertNotDispatched(TicketStatusChanged::class);
    expect(TicketActivity::query()->where('ticket_id', $ticket->id)->count())->toBe(3)
        ->and(Ticket::withoutGlobalScopes()->count())->toBe(1);
});
