<?php

use App\Enums\TicketStatus;
use App\Filament\Agent\Pages\MyTickets;
use App\Filament\Agent\Widgets\MyTicketStats;
use App\Models\Customer;
use App\Models\Department;
use App\Models\Ticket;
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

    $this->makeAgent = function (): User {
        $user = User::factory()->create(['active' => true]);
        $user->assignRole('Agent');

        return $user;
    };

    $this->makeTicket = function (array $attributes = []): Ticket {
        return Ticket::factory()->create(array_merge([
            'customer_id' => Customer::factory()->create()->id,
            'department_id' => Department::factory()->create()->id,
            'created_by_user_id' => User::factory()->create(['active' => true])->id,
            'status' => TicketStatus::New,
        ], $attributes));
    };
});

it('shows only tickets assigned to the authenticated agent', function () {
    $department = Department::factory()->create();
    $agent = ($this->makeAgent)();
    $agent->departments()->attach($department);

    $ownTicket = ($this->makeTicket)([
        'department_id' => $department->id,
        'assignee_user_id' => $agent->id,
        'title' => 'Mine assigned ticket',
    ]);

    $unassignedInSameDepartment = ($this->makeTicket)([
        'department_id' => $department->id,
        'assignee_user_id' => null,
        'title' => 'Department ticket not assigned',
    ]);

    $otherAgent = ($this->makeAgent)();
    $otherAgentTicket = ($this->makeTicket)([
        'department_id' => $department->id,
        'assignee_user_id' => $otherAgent->id,
        'title' => 'Other agent ticket',
    ]);

    $this->actingAs($agent);
    Filament::setCurrentPanel(Filament::getPanel('agent'));

    Livewire::test(MyTickets::class)
        ->assertCanSeeTableRecords([$ownTicket])
        ->assertCanNotSeeTableRecords([$unassignedInSameDepartment, $otherAgentTicket]);
});

it('shows assignment-scoped statistics for the authenticated agent only', function () {
    $department = Department::factory()->create();
    $agent = ($this->makeAgent)();
    $agent->departments()->attach($department);

    ($this->makeTicket)([
        'department_id' => $department->id,
        'assignee_user_id' => $agent->id,
        'status' => TicketStatus::New,
    ]);
    ($this->makeTicket)([
        'department_id' => $department->id,
        'assignee_user_id' => $agent->id,
        'status' => TicketStatus::InProgress,
    ]);
    ($this->makeTicket)([
        'department_id' => $department->id,
        'assignee_user_id' => $agent->id,
        'status' => TicketStatus::Resolved,
    ]);
    ($this->makeTicket)([
        'department_id' => $department->id,
        'assignee_user_id' => $agent->id,
        'status' => TicketStatus::Closed,
    ]);

    // Same department but not assigned to this agent: must not affect stats.
    ($this->makeTicket)([
        'department_id' => $department->id,
        'assignee_user_id' => null,
        'status' => TicketStatus::New,
    ]);

    $otherAgent = ($this->makeAgent)();
    ($this->makeTicket)([
        'department_id' => $department->id,
        'assignee_user_id' => $otherAgent->id,
        'status' => TicketStatus::New,
    ]);

    $this->actingAs($agent);
    Filament::setCurrentPanel(Filament::getPanel('agent'));

    Livewire::test(MyTicketStats::class)
        ->assertSee('My Open Tickets')
        ->assertSee('2')
        ->assertSee('My Resolved Tickets')
        ->assertSee('1')
        ->assertSee('My Closed Tickets')
        ->assertSee('My Total Tickets')
        ->assertSee('4');
});
