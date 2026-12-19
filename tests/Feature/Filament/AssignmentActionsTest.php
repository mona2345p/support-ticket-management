<?php

use App\Enums\TicketStatus;
use App\Filament\Admin\Resources\TicketResource\Pages\ViewTicket as AdminViewTicket;
use App\Filament\Agent\Resources\TicketResource\Pages\ViewTicket as AgentViewTicket;
use App\Filament\Supervisor\Resources\TicketResource;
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

    $this->makeTicket = function (Department $department, ?User $assignee = null): Ticket {
        return Ticket::factory()->create([
            'customer_id' => Customer::factory()->create()->id,
            'department_id' => $department->id,
            'assignee_user_id' => $assignee?->id,
            'created_by_user_id' => User::factory()->create(['active' => true])->id,
            'status' => TicketStatus::New,
        ]);
    };
});

it('allows an admin to assign a ticket from the admin panel', function () {
    $admin = ($this->makeActor)('Admin');
    $department = Department::factory()->create();
    $agent = ($this->makeAgent)($department);
    $ticket = ($this->makeTicket)($department);

    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $component = Livewire::test(AdminViewTicket::class, ['record' => $ticket->id])
        ->mountAction('assign_ticket');

    $component->set('mountedActions.0.data.assignee_user_id', $agent->id);
    $component->set('mountedActions.0.data.expected_version', $ticket->version);
    $component->callMountedAction()
        ->assertHasNoActionErrors();

    $ticket->refresh();

    expect($ticket->assignee_user_id)->toBe($agent->id)
        ->and($ticket->version)->toBe(1)
        ->and(TicketActivity::query()->where('ticket_id', $ticket->id)->where('event', 'assignment_changed')->count())->toBe(1);
});

it('allows a supervisor to assign only eligible active agents in scope and ticket department', function () {
    $department = Department::factory()->create();
    $otherDepartment = Department::factory()->create();
    $supervisor = ($this->makeActor)('Supervisor');
    $supervisor->departments()->attach($department);
    $supervisor = $supervisor->fresh();

    $eligibleAgent = ($this->makeAgent)($department);
    $inactiveAgent = ($this->makeAgent)($department, false);
    $outOfScopeAgent = ($this->makeAgent)($otherDepartment);
    $ticket = ($this->makeTicket)($department);

    $this->actingAs($supervisor);
    Filament::setCurrentPanel(Filament::getPanel('supervisor'));

    $options = TicketResource::assignableAgentOptions($ticket);

    expect($options)->toHaveKey($eligibleAgent->id)
        ->and($options)->not->toHaveKey($inactiveAgent->id)
        ->and($options)->not->toHaveKey($outOfScopeAgent->id);

    $component = Livewire::test(SupervisorViewTicket::class, ['record' => $ticket->id])
        ->mountAction('assign_ticket');

    $component->set('mountedActions.0.data.assignee_user_id', $eligibleAgent->id);
    $component->set('mountedActions.0.data.expected_version', $ticket->version);
    $component->callMountedAction()
        ->assertHasNoActionErrors();

    expect($ticket->refresh()->assignee_user_id)->toBe($eligibleAgent->id);
});

it('does not expose assignment controls to agents', function () {
    $department = Department::factory()->create();
    $agent = ($this->makeAgent)($department);
    $ticket = ($this->makeTicket)($department, $agent);

    $this->actingAs($agent);
    Filament::setCurrentPanel(Filament::getPanel('agent'));

    Livewire::test(AgentViewTicket::class, ['record' => $ticket->id])
        ->assertActionDoesNotExist('assign_ticket');
});
