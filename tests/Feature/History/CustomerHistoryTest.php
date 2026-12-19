<?php

use App\Enums\TicketStatus;
use App\Filament\Customer\Resources\TicketResource\Pages\ViewTicket as CustomerViewTicket;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\TicketActivity;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    foreach (['Admin', 'Supervisor', 'Agent', 'Customer'] as $roleName) {
        Role::findOrCreate($roleName, 'web');
    }

    $this->makeCustomerUser = function (Customer $customer, string $accountStatus = 'active', bool $active = true): User {
        $user = User::factory()->create(['active' => $active]);
        $user->assignRole('Customer');
        $approver = User::factory()->create(['active' => true]);

        $factory = CustomerAccount::factory();
        $factory = $accountStatus === 'active' ? $factory->active($approver) : $factory->pending();

        $factory->create([
            'user_id' => $user->id,
            'customer_id' => $customer->id,
        ]);

        return $user->fresh();
    };

    $this->makeTicket = function (Customer $customer): Ticket {
        $department = Department::factory()->create();
        $creator = User::factory()->create(['active' => true]);

        return Ticket::factory()->create([
            'customer_id' => $customer->id,
            'department_id' => $department->id,
            'created_by_user_id' => $creator->id,
            'status' => TicketStatus::New,
        ]);
    };
});

it('shows an active customer only their own ticket history with staff-only details hidden', function () {
    $customer = Customer::factory()->create();
    $customerUser = ($this->makeCustomerUser)($customer);
    $ticket = ($this->makeTicket)($customer);
    $actor = User::factory()->create(['active' => true, 'name' => 'Staff Actor']);

    TicketActivity::factory()->create([
        'ticket_id' => $ticket->id,
        'actor_user_id' => $actor->id,
        'event' => 'created',
        'before' => null,
        'after' => ['status' => TicketStatus::New->value],
        'created_at' => now()->subMinutes(3),
    ]);
    TicketActivity::factory()->create([
        'ticket_id' => $ticket->id,
        'actor_user_id' => $actor->id,
        'event' => 'status_changed',
        'before' => ['status' => TicketStatus::New->value],
        'after' => ['status' => TicketStatus::InProgress->value],
        'created_at' => now()->subMinutes(2),
    ]);
    TicketActivity::factory()->create([
        'ticket_id' => $ticket->id,
        'actor_user_id' => $actor->id,
        'event' => 'assignment_changed',
        'before' => ['assignee_user_id' => null],
        'after' => ['assignee_user_id' => 999],
        'created_at' => now()->subMinute(),
    ]);
    TicketActivity::factory()->create([
        'ticket_id' => $ticket->id,
        'actor_user_id' => $actor->id,
        'event' => 'internal_note_added',
        'before' => null,
        'after' => ['body' => 'SECRET-INTERNAL-NOTE'],
        'created_at' => now(),
    ]);

    $this->actingAs($customerUser);
    Filament::setCurrentPanel(Filament::getPanel('customer'));

    Livewire::test(CustomerViewTicket::class, ['record' => $ticket->id])
        ->assertOk();

    Livewire::test('App\\Filament\\Customer\\Resources\\TicketResource\\RelationManagers\\ActivitiesRelationManager', [
        'ownerRecord' => $ticket,
        'pageClass' => CustomerViewTicket::class,
    ])
        ->assertCanSeeTableRecords(
            TicketActivity::query()->where('ticket_id', $ticket->id)->whereIn('event', ['created', 'status_changed'])->get()
        )
        ->assertCanNotSeeTableRecords(
            TicketActivity::query()->where('ticket_id', $ticket->id)->whereIn('event', ['assignment_changed', 'internal_note_added'])->get()
        )
        ->assertDontSee('SECRET-INTERNAL-NOTE')
        ->assertDontSee('assignment_changed')
        ->assertDontSee('internal_note_added');
});

it('prevents a customer from viewing another customers ticket history including direct record access', function () {
    $customer = Customer::factory()->create();
    $otherCustomer = Customer::factory()->create();
    $customerUser = ($this->makeCustomerUser)($customer);
    $otherTicket = ($this->makeTicket)($otherCustomer);

    TicketActivity::factory()->create([
        'ticket_id' => $otherTicket->id,
        'actor_user_id' => User::factory()->create()->id,
        'event' => 'created',
        'before' => null,
        'after' => ['status' => TicketStatus::New->value],
    ]);

    $this->actingAs($customerUser);
    Filament::setCurrentPanel(Filament::getPanel('customer'));

    $this->get(route('filament.customer.resources.tickets.view', ['record' => $otherTicket]))
        ->assertNotFound();
});

it('blocks pending or inactive customer accounts and inactive users from ticket history access', function () {
    $customer = Customer::factory()->create();
    $ticket = ($this->makeTicket)($customer);

    TicketActivity::factory()->create([
        'ticket_id' => $ticket->id,
        'actor_user_id' => User::factory()->create()->id,
        'event' => 'created',
        'before' => null,
        'after' => ['status' => TicketStatus::New->value],
    ]);

    $pendingUser = ($this->makeCustomerUser)($customer, 'pending', true);
    $inactiveUser = ($this->makeCustomerUser)(Customer::factory()->create(), 'active', false);

    foreach ([$pendingUser, $inactiveUser] as $blockedUser) {
        $this->actingAs($blockedUser);
        Filament::setCurrentPanel(Filament::getPanel('customer'));

        $this->get(route('filament.customer.resources.tickets.view', ['record' => $ticket]))
            ->assertForbidden();
    }
});

it('keeps customer history scoped to the selected owned ticket when the customer owns multiple tickets', function () {
    $customer = Customer::factory()->create();
    $customerUser = ($this->makeCustomerUser)($customer);
    $ticketA = ($this->makeTicket)($customer);
    $ticketB = ($this->makeTicket)($customer);
    $actor = User::factory()->create(['active' => true]);

    $aCreated = TicketActivity::factory()->create([
        'ticket_id' => $ticketA->id,
        'actor_user_id' => $actor->id,
        'event' => 'created',
        'before' => null,
        'after' => ['status' => TicketStatus::New->value, 'marker' => 'TICKET-A'],
        'created_at' => now()->subMinutes(2),
    ]);
    $aStatus = TicketActivity::factory()->create([
        'ticket_id' => $ticketA->id,
        'actor_user_id' => $actor->id,
        'event' => 'status_changed',
        'before' => ['status' => TicketStatus::New->value],
        'after' => ['status' => TicketStatus::InProgress->value, 'marker' => 'TICKET-A'],
        'created_at' => now()->subMinute(),
    ]);
    $bCreated = TicketActivity::factory()->create([
        'ticket_id' => $ticketB->id,
        'actor_user_id' => $actor->id,
        'event' => 'created',
        'before' => null,
        'after' => ['status' => TicketStatus::New->value, 'marker' => 'TICKET-B'],
        'created_at' => now()->subMinutes(2),
    ]);
    $bStaffOnly = TicketActivity::factory()->create([
        'ticket_id' => $ticketB->id,
        'actor_user_id' => $actor->id,
        'event' => 'priority_changed',
        'before' => ['priority' => 'Low'],
        'after' => ['priority' => 'High', 'marker' => 'TICKET-B'],
        'created_at' => now()->subMinute(),
    ]);

    $this->actingAs($customerUser);
    Filament::setCurrentPanel(Filament::getPanel('customer'));

    Livewire::test('App\\Filament\\Customer\\Resources\\TicketResource\\RelationManagers\\ActivitiesRelationManager', [
        'ownerRecord' => $ticketA,
        'pageClass' => CustomerViewTicket::class,
    ])
        ->assertCanSeeTableRecords([$aCreated, $aStatus])
        ->assertCanNotSeeTableRecords([$bCreated, $bStaffOnly])
        ->assertDontSee('TICKET-B')
        ->assertDontSee('priority_changed');
});
