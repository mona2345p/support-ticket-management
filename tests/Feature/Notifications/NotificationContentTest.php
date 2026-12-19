<?php

use App\Actions\AddInternalNote;
use App\Actions\AddTicketReply;
use App\Actions\AssignTicket;
use App\Actions\ChangeTicketStatus;
use App\Actions\CreateTicket;
use App\Enums\CommentVisibility;
use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\TicketComment;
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

    $this->assertPayloadExcludes = function (string $needle, User $recipient, string $notificationClass): void {
        $notifications = Notification::sent($recipient, $notificationClass);

        expect($notifications)->not->toBeEmpty();

        foreach ($notifications as $notification) {
            $payloads = [];

            if (method_exists($notification, 'toDatabase')) {
                $payloads[] = $notification->toDatabase($recipient);
            }

            if (method_exists($notification, 'toArray')) {
                $payloads[] = $notification->toArray($recipient);
            }

            if (method_exists($notification, 'toMail')) {
                $payloads[] = $notification->toMail($recipient);
            }

            expect($payloads)->not->toBeEmpty()
                ->and(json_encode($payloads, JSON_THROW_ON_ERROR))->not->toContain($needle);
        }
    };
});

it('excludes a supervisor from notifications for a ticket they created', function () {
    Notification::fake();

    $department = Department::factory()->create();
    $otherDepartment = Department::factory()->create();
    $actorSupervisor = ($this->makeSupervisor)($department);
    $otherSupervisor = ($this->makeSupervisor)($department);
    $otherDepartmentSupervisor = ($this->makeSupervisor)($otherDepartment);
    $customer = Customer::factory()->create();
    $customerUser = ($this->makeCustomerUser)($customer);

    $ticket = app(CreateTicket::class)->execute([
        'title' => 'Printer outage',
        'description' => 'The office printer is offline.',
        'customer_id' => $customer->id,
        'department_id' => $department->id,
        'priority' => TicketPriority::High->value,
        'due_date' => now()->addDays(3)->toDateString(),
    ], $actorSupervisor);

    expect($ticket->assignee_user_id)->toBeNull();

    ($this->assertSentOnDatabaseOnly)($otherSupervisor, SupervisorTicketEvent::class);

    Notification::assertNotSentTo($actorSupervisor, SupervisorTicketEvent::class);

    ($this->assertNotNotified)(
        $actorSupervisor,
        $otherDepartmentSupervisor,
        $customerUser,
    );
});

it('excludes a supervisor from notifications for an assignment they performed', function () {
    Notification::fake();

    $department = Department::factory()->create();
    $actorSupervisor = ($this->makeSupervisor)($department);
    $otherSupervisor = ($this->makeSupervisor)($department);
    $assignee = ($this->makeAgent)($department);
    $creator = User::factory()->create(['active' => true]);
    $customer = Customer::factory()->create();
    $customerUser = ($this->makeCustomerUser)($customer);
    $ticket = ($this->makeTicket)($customer, $department, null, $creator);

    app(AssignTicket::class)->execute([
        'ticket_id' => $ticket->id,
        'assignee_user_id' => $assignee->id,
        'expected_version' => $ticket->version,
    ], $actorSupervisor);

    ($this->assertSentOnDatabaseOnly)($assignee, TicketEvent::class);
    ($this->assertSentOnDatabaseOnly)($otherSupervisor, SupervisorTicketEvent::class);

    Notification::assertNotSentTo($actorSupervisor, SupervisorTicketEvent::class);

    ($this->assertNotNotified)(
        $actorSupervisor,
        $creator,
        $customerUser,
    );
});

it('excludes the acting assigned agent from notifications for a status change', function () {
    Notification::fake();

    $department = Department::factory()->create();
    $actorAgent = ($this->makeAgent)($department);
    $creatorAgent = ($this->makeAgent)($department);
    $supervisor = ($this->makeSupervisor)($department);
    $customer = Customer::factory()->create();
    $customerUser = ($this->makeCustomerUser)($customer);
    $ticket = ($this->makeTicket)($customer, $department, $actorAgent, $creatorAgent);

    app(ChangeTicketStatus::class)->execute([
        'ticket_id' => $ticket->id,
        'status' => TicketStatus::InProgress->value,
        'expected_version' => $ticket->version,
    ], $actorAgent);

    ($this->assertSentOnDatabaseOnly)($creatorAgent, TicketEvent::class);
    ($this->assertSentOnDatabaseOnly)($supervisor, SupervisorTicketEvent::class);
    ($this->assertSentOnDatabaseAndMail)($customerUser, CustomerTicketStatusChanged::class);

    Notification::assertNotSentTo($actorAgent, TicketEvent::class);

    ($this->assertNotNotified)($actorAgent);
});

it('excludes the acting assigned agent from notifications for a customer-visible reply', function () {
    Notification::fake();

    $department = Department::factory()->create();
    $actorAgent = ($this->makeAgent)($department);
    $creatorAgent = ($this->makeAgent)($department);
    $supervisor = ($this->makeSupervisor)($department);
    $customer = Customer::factory()->create();
    $customerUser = ($this->makeCustomerUser)($customer);
    $ticket = ($this->makeTicket)($customer, $department, $actorAgent, $creatorAgent);

    app(AddTicketReply::class)->execute([
        'ticket_id' => $ticket->id,
        'body' => 'We have replaced the failed part and tested the printer.',
    ], $actorAgent);

    ($this->assertSentOnDatabaseAndMail)($customerUser, CustomerVisibleReplyAdded::class);

    Notification::assertNotSentTo($actorAgent, TicketEvent::class);

    ($this->assertNotNotified)(
        $actorAgent,
        $creatorAgent,
        $supervisor,
    );
});

it('does not notify any recipient when an internal note is added', function () {
    Notification::fake();

    $department = Department::factory()->create();
    $admin = ($this->makeActor)('Admin');
    $assignedAgent = ($this->makeAgent)($department);
    $creatorAgent = ($this->makeAgent)($department);
    $supervisor = ($this->makeSupervisor)($department);
    $customer = Customer::factory()->create();
    $customerUser = ($this->makeCustomerUser)($customer);
    $ticket = ($this->makeTicket)($customer, $department, $assignedAgent, $creatorAgent);
    $internalBody = 'INTERNAL_ONLY_NOTE_MUST_NOT_NOTIFY';

    $note = app(AddInternalNote::class)->execute([
        'ticket_id' => $ticket->id,
        'body' => $internalBody,
    ], $admin);

    expect($note->visibility)->toBe(CommentVisibility::InternalNote)
        ->and(TicketComment::withoutGlobalScopes()->whereKey($note->id)->exists())->toBeTrue();

    Notification::assertNothingSentTo($assignedAgent);
    Notification::assertNothingSentTo($creatorAgent);
    Notification::assertNothingSentTo($supervisor);
    Notification::assertNothingSentTo($customerUser);
    Notification::assertNothingSent();
});

it('does not include internal-note content in status-change notification payloads', function () {
    Notification::fake();

    $department = Department::factory()->create();
    $admin = ($this->makeActor)('Admin');
    $assignedAgent = ($this->makeAgent)($department);
    $creatorAgent = ($this->makeAgent)($department);
    $supervisor = ($this->makeSupervisor)($department);
    $customer = Customer::factory()->create();
    $customerUser = ($this->makeCustomerUser)($customer);
    $ticket = ($this->makeTicket)($customer, $department, $assignedAgent, $creatorAgent);
    $internalBody = 'INTERNAL_ONLY_STATUS_CHANGE_NOTE';

    app(AddInternalNote::class)->execute([
        'ticket_id' => $ticket->id,
        'body' => $internalBody,
    ], $admin);

    app(ChangeTicketStatus::class)->execute([
        'ticket_id' => $ticket->id,
        'status' => TicketStatus::InProgress->value,
        'expected_version' => $ticket->version,
    ], $admin);

    ($this->assertSentOnDatabaseOnly)($assignedAgent, TicketEvent::class);
    ($this->assertSentOnDatabaseOnly)($creatorAgent, TicketEvent::class);
    ($this->assertSentOnDatabaseOnly)($supervisor, SupervisorTicketEvent::class);
    ($this->assertSentOnDatabaseAndMail)($customerUser, CustomerTicketStatusChanged::class);

    ($this->assertPayloadExcludes)($internalBody, $assignedAgent, TicketEvent::class);
    ($this->assertPayloadExcludes)($internalBody, $creatorAgent, TicketEvent::class);
    ($this->assertPayloadExcludes)($internalBody, $supervisor, SupervisorTicketEvent::class);
    ($this->assertPayloadExcludes)($internalBody, $customerUser, CustomerTicketStatusChanged::class);
});

it('does not include internal-note content in customer-visible reply notification payloads', function () {
    Notification::fake();

    $department = Department::factory()->create();
    $admin = ($this->makeActor)('Admin');
    $assignedAgent = ($this->makeAgent)($department);
    $creatorAgent = ($this->makeAgent)($department);
    $supervisor = ($this->makeSupervisor)($department);
    $customer = Customer::factory()->create();
    $customerUser = ($this->makeCustomerUser)($customer);
    $ticket = ($this->makeTicket)($customer, $department, $assignedAgent, $creatorAgent);
    $internalBody = 'INTERNAL_ONLY_REPLY_NOTE';

    app(AddInternalNote::class)->execute([
        'ticket_id' => $ticket->id,
        'body' => $internalBody,
    ], $admin);

    app(AddTicketReply::class)->execute([
        'ticket_id' => $ticket->id,
        'body' => 'We have replaced the failed part and tested the printer.',
    ], $admin);

    ($this->assertSentOnDatabaseOnly)($assignedAgent, TicketEvent::class);
    ($this->assertSentOnDatabaseAndMail)($customerUser, CustomerVisibleReplyAdded::class);

    ($this->assertPayloadExcludes)($internalBody, $assignedAgent, TicketEvent::class);
    ($this->assertPayloadExcludes)($internalBody, $customerUser, CustomerVisibleReplyAdded::class);
});
