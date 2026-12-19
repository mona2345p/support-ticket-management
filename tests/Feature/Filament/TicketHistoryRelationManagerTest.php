<?php

use App\Enums\TicketStatus;
use App\Filament\Admin\Resources\TicketResource\Pages\ViewTicket as AdminViewTicket;
use App\Filament\Admin\Resources\TicketResource\RelationManagers\ActivitiesRelationManager as AdminActivities;
use App\Filament\Agent\Resources\TicketResource\Pages\ViewTicket as AgentViewTicket;
use App\Filament\Agent\Resources\TicketResource\RelationManagers\ActivitiesRelationManager as AgentActivities;
use App\Filament\Supervisor\Resources\TicketResource\Pages\ViewTicket as SupervisorViewTicket;
use App\Filament\Supervisor\Resources\TicketResource\RelationManagers\ActivitiesRelationManager as SupervisorActivities;
use App\Models\Customer;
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
});

function makeStaffHistoryTicket(): array
{
    $departmentA = Department::factory()->create(['name' => 'Dept A']);
    $departmentB = Department::factory()->create(['name' => 'Dept B']);

    $admin = User::factory()->create(['active' => true]);
    $admin->assignRole('Admin');

    $supervisor = User::factory()->create(['active' => true]);
    $supervisor->assignRole('Supervisor');
    $supervisor->departments()->attach($departmentA);

    $agent = User::factory()->create(['active' => true]);
    $agent->assignRole('Agent');
    $agent->departments()->attach($departmentA);

    $otherAgent = User::factory()->create(['active' => true]);
    $otherAgent->assignRole('Agent');
    $otherAgent->departments()->attach($departmentB);

    $customer = Customer::factory()->create();

    $ticketA = Ticket::factory()->create([
        'customer_id' => $customer->id,
        'department_id' => $departmentA->id,
        'created_by_user_id' => $admin->id,
        'assignee_user_id' => $agent->id,
        'status' => TicketStatus::InProgress,
    ]);

    $ticketB = Ticket::factory()->create([
        'customer_id' => $customer->id,
        'department_id' => $departmentB->id,
        'created_by_user_id' => $admin->id,
        'assignee_user_id' => $otherAgent->id,
        'status' => TicketStatus::New,
    ]);

    $a1 = TicketActivity::factory()->create([
        'ticket_id' => $ticketA->id,
        'actor_user_id' => $admin->id,
        'event' => 'created',
        'before' => null,
        'after' => ['status' => TicketStatus::New->value],
        'created_at' => now()->subMinutes(5),
    ]);
    $a2 = TicketActivity::factory()->create([
        'ticket_id' => $ticketA->id,
        'actor_user_id' => $supervisor->id,
        'event' => 'assignment_changed',
        'before' => ['assignee_user_id' => null],
        'after' => ['assignee_user_id' => $agent->id],
        'created_at' => now()->subMinutes(4),
    ]);
    $a3 = TicketActivity::factory()->create([
        'ticket_id' => $ticketA->id,
        'actor_user_id' => $agent->id,
        'event' => 'status_changed',
        'before' => ['status' => TicketStatus::New->value],
        'after' => ['status' => TicketStatus::InProgress->value],
        'created_at' => now()->subMinutes(3),
    ]);
    $b1 = TicketActivity::factory()->create([
        'ticket_id' => $ticketB->id,
        'actor_user_id' => $admin->id,
        'event' => 'created',
        'before' => null,
        'after' => ['status' => TicketStatus::New->value],
        'created_at' => now()->subMinute(),
    ]);

    return compact('admin', 'supervisor', 'agent', 'otherAgent', 'ticketA', 'ticketB', 'a1', 'a2', 'a3', 'b1');
}

it('shows admin full ticket history in chronological order and read-only', function () {
    $data = makeStaffHistoryTicket();

    $this->actingAs($data['admin']);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(AdminActivities::class, [
        'ownerRecord' => $data['ticketA'],
        'pageClass' => AdminViewTicket::class,
    ])
        ->assertCanSeeTableRecords([$data['a1'], $data['a2'], $data['a3']], inOrder: true)
        ->assertCanNotSeeTableRecords([$data['b1']])
        ->assertTableActionDoesNotExist('edit')
        ->assertTableActionDoesNotExist('delete')
        ->assertTableBulkActionDoesNotExist('delete');
});

it('shows supervisor only assigned-department ticket history and blocks out-of-scope access', function () {
    $data = makeStaffHistoryTicket();

    $this->actingAs($data['supervisor']);
    Filament::setCurrentPanel(Filament::getPanel('supervisor'));

    Livewire::test(SupervisorActivities::class, [
        'ownerRecord' => $data['ticketA'],
        'pageClass' => SupervisorViewTicket::class,
    ])
        ->assertCanSeeTableRecords([$data['a1'], $data['a2'], $data['a3']], inOrder: true)
        ->assertCanNotSeeTableRecords([$data['b1']])
        ->assertTableActionDoesNotExist('create');

    $this->get(route('filament.supervisor.resources.tickets.view', ['record' => $data['ticketB']]))
        ->assertNotFound();
});

it('shows agent assigned ticket history and blocks unassigned ticket access', function () {
    $data = makeStaffHistoryTicket();

    $this->actingAs($data['agent']);
    Filament::setCurrentPanel(Filament::getPanel('agent'));

    Livewire::test(AgentActivities::class, [
        'ownerRecord' => $data['ticketA'],
        'pageClass' => AgentViewTicket::class,
    ])
        ->assertCanSeeTableRecords([$data['a1'], $data['a2'], $data['a3']], inOrder: true)
        ->assertCanNotSeeTableRecords([$data['b1']]);

    $this->get(route('filament.agent.resources.tickets.view', ['record' => $data['ticketB']]))
        ->assertNotFound();
});
