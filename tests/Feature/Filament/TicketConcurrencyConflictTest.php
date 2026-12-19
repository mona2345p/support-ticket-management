<?php

use App\Enums\TicketStatus;
use App\Filament\Agent\Resources\TicketResource\Pages\ViewTicket as AgentViewTicket;
use App\Filament\Supervisor\Resources\TicketResource\Pages\ViewTicket as SupervisorViewTicket;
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
});

it('shows a conflict notification and refreshes the ticket when an agent status update is stale', function () {
    $department = Department::factory()->create();
    $agent = ($this->makeAgent)($department);
    $ticket = Ticket::factory()->create([
        'customer_id' => Customer::factory()->create()->id,
        'department_id' => $department->id,
        'assignee_user_id' => $agent->id,
        'created_by_user_id' => User::factory()->create(['active' => true])->id,
        'status' => TicketStatus::New,
    ]);

    $this->actingAs($agent);
    Filament::setCurrentPanel(Filament::getPanel('agent'));

    $component = Livewire::test(AgentViewTicket::class, ['record' => $ticket->id])
        ->mountAction('change_status');

    $ticket->forceFill([
        'status' => TicketStatus::InProgress,
        'version' => 1,
    ])->save();

    $component
        ->set('mountedActions.0.data.status', TicketStatus::Resolved->value)
        ->set('mountedActions.0.data.expected_version', 0)
        ->callMountedAction()
        ->assertNotified('Status conflict');

    $ticket->refresh();

    expect($ticket->status)->toBe(TicketStatus::InProgress)
        ->and($ticket->version)->toBe(1)
        ->and(TicketActivity::query()->where('ticket_id', $ticket->id)->count())->toBe(0)
        ->and($component->instance()->getRecord()->status)->toBe(TicketStatus::InProgress)
        ->and($component->instance()->getRecord()->version)->toBe(1);
});

it('shows a conflict notification and refreshes the ticket when a supervisor assignment update is stale', function () {
    $department = Department::factory()->create();
    $supervisor = ($this->makeActor)('Supervisor');
    $supervisor->departments()->attach($department);
    $supervisor = $supervisor->fresh();
    $originalAssignee = ($this->makeAgent)($department);
    $attemptedAssignee = ($this->makeAgent)($department);
    $latestAssignee = ($this->makeAgent)($department);

    $ticket = Ticket::factory()->create([
        'customer_id' => Customer::factory()->create()->id,
        'department_id' => $department->id,
        'assignee_user_id' => $originalAssignee->id,
        'created_by_user_id' => User::factory()->create(['active' => true])->id,
        'status' => TicketStatus::New,
    ]);

    $this->actingAs($supervisor);
    Filament::setCurrentPanel(Filament::getPanel('supervisor'));

    $component = Livewire::test(SupervisorViewTicket::class, ['record' => $ticket->id])
        ->mountAction('assign_ticket');

    $ticket->forceFill([
        'assignee_user_id' => $latestAssignee->id,
        'version' => 1,
    ])->save();

    $component
        ->set('mountedActions.0.data.assignee_user_id', $attemptedAssignee->id)
        ->set('mountedActions.0.data.expected_version', 0)
        ->callMountedAction()
        ->assertNotified('Assignment conflict');

    $ticket->refresh();

    expect($ticket->assignee_user_id)->toBe($latestAssignee->id)
        ->and($ticket->version)->toBe(1)
        ->and(TicketActivity::query()->where('ticket_id', $ticket->id)->count())->toBe(0)
        ->and($component->instance()->getRecord()->assignee_user_id)->toBe($latestAssignee->id)
        ->and($component->instance()->getRecord()->version)->toBe(1);
});
