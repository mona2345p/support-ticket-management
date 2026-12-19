<?php

use App\Actions\AddTicketReply;
use App\Actions\AssignTicket;
use App\Actions\ChangeTicketStatus;
use App\Actions\CreateTicket;
use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\CustomerTicketStatusChanged;
use App\Notifications\CustomerVisibleReplyAdded;
use App\Notifications\SupervisorTicketEvent;
use App\Notifications\TicketEvent;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    Permission::findOrCreate('create-ticket', 'web');

    foreach (['Admin', 'Supervisor', 'Agent', 'Customer'] as $roleName) {
        Role::findOrCreate($roleName, 'web')->givePermissionTo('create-ticket');
    }

    $this->makeActor = function (string $roleName, bool $active = true): User {
        $user = User::factory()->create(['active' => $active]);
        $user->assignRole($roleName);

        return $user;
    };

    $this->makeAgent = function (Department $department, bool $active = true): User {
        $agent = ($this->makeActor)('Agent', $active);
        $agent->departments()->attach($department);

        return $agent->fresh();
    };

    $this->makeSupervisor = function (Department ...$departments): User {
        $supervisor = ($this->makeActor)('Supervisor');

        foreach ($departments as $department) {
            $supervisor->departments()->attach($department);
        }

        return $supervisor->fresh();
    };

    $this->makeCustomerUser = function (Customer $customer, bool $active = true): User {
        $user = ($this->makeActor)('Customer');
        $approver = User::factory()->create(['active' => true]);

        $account = $active
            ? CustomerAccount::factory()->active($approver)
            : CustomerAccount::factory()->pending();

        $account->create([
            'user_id' => $user->id,
            'customer_id' => $customer->id,
        ]);

        return $user;
    };

    $this->makeTicket = function (
        Customer $customer,
        Department $department,
        ?User $assignee = null,
        ?User $creator = null,
        TicketStatus $status = TicketStatus::New,
    ): Ticket {
        return Ticket::factory()->create([
            'customer_id' => $customer->id,
            'department_id' => $department->id,
            'assignee_user_id' => $assignee?->id,
            'created_by_user_id' => ($creator ?? User::factory()->create(['active' => true]))->id,
            'status' => $status,
            'version' => 0,
        ]);
    };

    $this->assertSentOnDatabaseOnly = function (User $user, string $notificationClass): void {
        Notification::assertSentTo(
            $user,
            $notificationClass,
            fn ($notification, array $channels): bool => in_array('database', $channels, true)
                && ! in_array('mail', $channels, true),
        );

        Notification::assertSentToTimes($user, $notificationClass, 1);
    };

    $this->assertSentOnDatabaseAndMail = function (User $user, string $notificationClass): void {
        Notification::assertSentTo(
            $user,
            $notificationClass,
            fn ($notification, array $channels): bool => in_array('database', $channels, true)
                && in_array('mail', $channels, true),
        );

        Notification::assertSentToTimes($user, $notificationClass, 1);
    };

    $this->assertNotNotified = function (User ...$users): void {
        foreach ($users as $user) {
            Notification::assertNothingSentTo($user);
        }
    };
});

it('notifies the new assignee and relevant supervisors on assignment and excludes other recipients', function () {
    Notification::fake();

    $department = Department::factory()->create();
    $otherDepartment = Department::factory()->create();
    $admin = ($this->makeActor)('Admin');
    $creatorAgent = ($this->makeAgent)($department);
    $oldAssignee = ($this->makeAgent)($department);
    $newAssignee = ($this->makeAgent)($department);
    $otherAgent = ($this->makeAgent)($department);
    $otherDepartmentAgent = ($this->makeAgent)($otherDepartment);
    $supervisor = ($this->makeSupervisor)($department);
    $secondSupervisor = ($this->makeSupervisor)($department);
    $otherSupervisor = ($this->makeSupervisor)($otherDepartment);
    $customer = Customer::factory()->create();
    $customerUser = ($this->makeCustomerUser)($customer);
    $ticket = ($this->makeTicket)($customer, $department, $oldAssignee, $creatorAgent);

    app(AssignTicket::class)->execute([
        'ticket_id' => $ticket->id,
        'assignee_user_id' => $newAssignee->id,
        'expected_version' => $ticket->version,
    ], $admin);

    ($this->assertSentOnDatabaseOnly)($newAssignee, TicketEvent::class);
    ($this->assertSentOnDatabaseOnly)($supervisor, SupervisorTicketEvent::class);
    ($this->assertSentOnDatabaseOnly)($secondSupervisor, SupervisorTicketEvent::class);

    Notification::assertNotSentTo($newAssignee, SupervisorTicketEvent::class);
    Notification::assertNotSentTo($supervisor, TicketEvent::class);
    Notification::assertNotSentTo($secondSupervisor, TicketEvent::class);

    ($this->assertNotNotified)(
        $oldAssignee,
        $creatorAgent,
        $otherAgent,
        $otherDepartmentAgent,
        $otherSupervisor,
        $customerUser,
        $admin,
    );
});

it('notifies only relevant supervisors when a ticket is created', function () {
    Notification::fake();

    $department = Department::factory()->create();
    $otherDepartment = Department::factory()->create();
    $admin = ($this->makeActor)('Admin');
    $supervisor = ($this->makeSupervisor)($department);
    $secondSupervisor = ($this->makeSupervisor)($department);
    $otherSupervisor = ($this->makeSupervisor)($otherDepartment);
    $agent = ($this->makeAgent)($department);
    $otherAgent = ($this->makeAgent)($otherDepartment);
    $customer = Customer::factory()->create();
    $customerUser = ($this->makeCustomerUser)($customer);

    $ticket = app(CreateTicket::class)->execute([
        'title' => 'Printer outage',
        'description' => 'The office printer is offline.',
        'customer_id' => $customer->id,
        'department_id' => $department->id,
        'priority' => TicketPriority::High->value,
        'due_date' => now()->addDays(3)->toDateString(),
    ], $admin);

    expect($ticket->assignee_user_id)->toBeNull();

    ($this->assertSentOnDatabaseOnly)($supervisor, SupervisorTicketEvent::class);
    ($this->assertSentOnDatabaseOnly)($secondSupervisor, SupervisorTicketEvent::class);

    Notification::assertNotSentTo($supervisor, TicketEvent::class);
    Notification::assertNotSentTo($secondSupervisor, TicketEvent::class);

    ($this->assertNotNotified)(
        $otherSupervisor,
        $agent,
        $otherAgent,
        $customerUser,
        $admin,
    );
});

it('notifies assigned staff, the staff creator, supervisors, and the owning customer on a status change', function () {
    Notification::fake();

    $department = Department::factory()->create();
    $otherDepartment = Department::factory()->create();
    $admin = ($this->makeActor)('Admin');
    $assignedAgent = ($this->makeAgent)($department);
    $creatorAgent = ($this->makeAgent)($department);
    $otherAgent = ($this->makeAgent)($department);
    $otherDepartmentAgent = ($this->makeAgent)($otherDepartment);
    $supervisor = ($this->makeSupervisor)($department);
    $secondSupervisor = ($this->makeSupervisor)($department);
    $otherSupervisor = ($this->makeSupervisor)($otherDepartment);
    $customer = Customer::factory()->create();
    $customerUser = ($this->makeCustomerUser)($customer);
    $otherCustomer = Customer::factory()->create();
    $otherCustomerUser = ($this->makeCustomerUser)($otherCustomer);
    $ticket = ($this->makeTicket)($customer, $department, $assignedAgent, $creatorAgent);

    app(ChangeTicketStatus::class)->execute([
        'ticket_id' => $ticket->id,
        'status' => TicketStatus::InProgress->value,
        'expected_version' => $ticket->version,
    ], $admin);

    ($this->assertSentOnDatabaseOnly)($assignedAgent, TicketEvent::class);
    ($this->assertSentOnDatabaseOnly)($creatorAgent, TicketEvent::class);
    ($this->assertSentOnDatabaseOnly)($supervisor, SupervisorTicketEvent::class);
    ($this->assertSentOnDatabaseOnly)($secondSupervisor, SupervisorTicketEvent::class);
    ($this->assertSentOnDatabaseAndMail)($customerUser, CustomerTicketStatusChanged::class);

    Notification::assertNotSentTo($customerUser, TicketEvent::class);
    Notification::assertNotSentTo($assignedAgent, SupervisorTicketEvent::class);
    Notification::assertNotSentTo($creatorAgent, SupervisorTicketEvent::class);
    Notification::assertNotSentTo($supervisor, TicketEvent::class);
    Notification::assertNotSentTo($secondSupervisor, TicketEvent::class);

    ($this->assertNotNotified)(
        $otherAgent,
        $otherDepartmentAgent,
        $otherSupervisor,
        $otherCustomerUser,
        $admin,
    );
});

it('does not treat a customer who created the ticket as a staff creator on a status change', function () {
    Notification::fake();

    $department = Department::factory()->create();
    $admin = ($this->makeActor)('Admin');
    $assignedAgent = ($this->makeAgent)($department);
    $supervisor = ($this->makeSupervisor)($department);
    $customer = Customer::factory()->create();
    $customerUser = ($this->makeCustomerUser)($customer);
    $ticket = ($this->makeTicket)($customer, $department, $assignedAgent, $customerUser);

    app(ChangeTicketStatus::class)->execute([
        'ticket_id' => $ticket->id,
        'status' => TicketStatus::InProgress->value,
        'expected_version' => $ticket->version,
    ], $admin);

    ($this->assertSentOnDatabaseOnly)($assignedAgent, TicketEvent::class);
    ($this->assertSentOnDatabaseOnly)($supervisor, SupervisorTicketEvent::class);
    ($this->assertSentOnDatabaseAndMail)($customerUser, CustomerTicketStatusChanged::class);

    Notification::assertNotSentTo($customerUser, TicketEvent::class);
});

it('notifies the assigned agent and owning customer on a customer-visible reply only', function () {
    Notification::fake();

    $department = Department::factory()->create();
    $admin = ($this->makeActor)('Admin');
    $assignedAgent = ($this->makeAgent)($department);
    $creatorAgent = ($this->makeAgent)($department);
    $otherAgent = ($this->makeAgent)($department);
    $supervisor = ($this->makeSupervisor)($department);
    $customer = Customer::factory()->create();
    $customerUser = ($this->makeCustomerUser)($customer);
    $otherCustomer = Customer::factory()->create();
    $otherCustomerUser = ($this->makeCustomerUser)($otherCustomer);
    $ticket = ($this->makeTicket)($customer, $department, $assignedAgent, $creatorAgent);

    app(AddTicketReply::class)->execute([
        'ticket_id' => $ticket->id,
        'body' => 'We have replaced the failed part and tested the printer.',
    ], $admin);

    ($this->assertSentOnDatabaseOnly)($assignedAgent, TicketEvent::class);
    ($this->assertSentOnDatabaseAndMail)($customerUser, CustomerVisibleReplyAdded::class);

    Notification::assertNotSentTo($assignedAgent, CustomerVisibleReplyAdded::class);
    Notification::assertNotSentTo($customerUser, TicketEvent::class);

    ($this->assertNotNotified)(
        $creatorAgent,
        $otherAgent,
        $supervisor,
        $otherCustomerUser,
        $admin,
    );
});
