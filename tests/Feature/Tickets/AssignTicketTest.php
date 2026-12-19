<?php

use App\Actions\AssignTicket;
use App\Events\TicketAssigned;
use App\Exceptions\TicketConcurrencyException;
use App\Models\Customer;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\TicketActivity;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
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
        $customer = Customer::factory()->create();
        $creator = User::factory()->create(['active' => true]);
        $creator->assignRole('Admin');

        return Ticket::factory()
            ->for($customer)
            ->for($department)
            ->createdBy($creator)
            ->create([
                'assignee_user_id' => $assignee?->id,
            ]);
    };
});

it('allows an admin to assign and reassign a ticket to an eligible active agent in the ticket department', function () {
    $admin = ($this->makeActor)('Admin');
    $department = Department::factory()->create();
    $originalAssignee = ($this->makeAgent)($department);
    $newAssignee = ($this->makeAgent)($department);
    $ticket = ($this->makeTicket)($department, $originalAssignee);
    $originalCustomerId = $ticket->customer_id;
    $originalDepartmentId = $ticket->department_id;
    $originalTitle = $ticket->title;
    $originalVersion = $ticket->version;

    $assigned = app(AssignTicket::class)->execute([
        'ticket_id' => $ticket->id,
        'assignee_user_id' => $newAssignee->id,
        'expected_version' => $originalVersion,
    ], $admin);

    $fresh = Ticket::withoutGlobalScopes()->findOrFail($ticket->id);

    expect($assigned->assignee_user_id)->toBe($newAssignee->id)
        ->and($assigned->version)->toBe($originalVersion + 1)
        ->and($fresh->assignee_user_id)->toBe($newAssignee->id)
        ->and($fresh->customer_id)->toBe($originalCustomerId)
        ->and($fresh->department_id)->toBe($originalDepartmentId)
        ->and($fresh->title)->toBe($originalTitle);
});

it('allows a supervisor to assign a ticket within an assigned department to an eligible active agent', function () {
    $department = Department::factory()->create();
    $supervisor = ($this->makeActor)('Supervisor');
    $supervisor->departments()->attach($department);
    $supervisor = $supervisor->fresh();
    $agent = ($this->makeAgent)($department);
    $ticket = ($this->makeTicket)($department);
    $originalVersion = $ticket->version;

    $assigned = app(AssignTicket::class)->execute([
        'ticket_id' => $ticket->id,
        'assignee_user_id' => $agent->id,
        'expected_version' => $originalVersion,
    ], $supervisor);

    $fresh = Ticket::withoutGlobalScopes()->findOrFail($ticket->id);

    expect($assigned->assignee_user_id)->toBe($agent->id)
        ->and($assigned->version)->toBe($originalVersion + 1)
        ->and($fresh->assignee_user_id)->toBe($agent->id)
        ->and($fresh->department_id)->toBe($department->id)
        ->and($fresh->customer_id)->toBe($ticket->customer_id);
});

it('denies supervisor assignment outside their department scope', function () {
    $assignedDepartment = Department::factory()->create();
    $otherDepartment = Department::factory()->create();
    $supervisor = ($this->makeActor)('Supervisor');
    $supervisor->departments()->attach($assignedDepartment);
    $supervisor = $supervisor->fresh();
    $agent = ($this->makeAgent)($otherDepartment);
    $ticket = ($this->makeTicket)($otherDepartment);
    $originalVersion = $ticket->version;

    expect(fn () => app(AssignTicket::class)->execute([
        'ticket_id' => $ticket->id,
        'assignee_user_id' => $agent->id,
        'expected_version' => $originalVersion,
    ], $supervisor))->toThrow(AuthorizationException::class);

    $fresh = Ticket::withoutGlobalScopes()->findOrFail($ticket->id);

    expect($fresh->assignee_user_id)->toBeNull()
        ->and($fresh->version)->toBe($originalVersion)
        ->and($fresh->department_id)->toBe($otherDepartment->id)
        ->and($fresh->customer_id)->toBe($ticket->customer_id);
});

it('denies agent and customer assignment actions', function (string $role) {
    $department = Department::factory()->create();
    $actor = ($this->makeActor)($role);
    $agent = ($this->makeAgent)($department);

    if ($role === 'Agent') {
        $actor->departments()->attach($department);
        $actor = $actor->fresh();
        $ticket = ($this->makeTicket)($department, $actor);
    } else {
        $ticket = ($this->makeTicket)($department);
    }

    $originalVersion = $ticket->version;
    $originalAssignee = $ticket->assignee_user_id;

    expect(fn () => app(AssignTicket::class)->execute([
        'ticket_id' => $ticket->id,
        'assignee_user_id' => $agent->id,
        'expected_version' => $originalVersion,
    ], $actor))->toThrow(AuthorizationException::class);

    $fresh = Ticket::withoutGlobalScopes()->findOrFail($ticket->id);

    expect($fresh->assignee_user_id)->toBe($originalAssignee)
        ->and($fresh->version)->toBe($originalVersion)
        ->and($fresh->department_id)->toBe($department->id);
})->with(['Agent', 'Customer']);

it('rejects inactive actors and invalid or ineligible assignees', function () {
    $department = Department::factory()->create();
    $otherDepartment = Department::factory()->create();
    $admin = ($this->makeActor)('Admin');
    $inactiveAdmin = ($this->makeActor)('Admin', false);
    $ticket = ($this->makeTicket)($department);
    $activeAgent = ($this->makeAgent)($department);
    $inactiveAgent = ($this->makeAgent)($department, false);
    $otherDepartmentAgent = ($this->makeAgent)($otherDepartment);
    $nonAgentUser = ($this->makeActor)('Supervisor');
    $nonAgentUser->departments()->attach($department);

    expect(fn () => app(AssignTicket::class)->execute([
        'ticket_id' => $ticket->id,
        'assignee_user_id' => $activeAgent->id,
        'expected_version' => $ticket->version,
    ], $inactiveAdmin))->toThrow(AuthorizationException::class);

    $fresh = Ticket::withoutGlobalScopes()->findOrFail($ticket->id);
    expect($fresh->assignee_user_id)->toBeNull()->and($fresh->version)->toBe(0);

    foreach ([$inactiveAgent, $otherDepartmentAgent, $nonAgentUser] as $invalidAssignee) {
        expect(fn () => app(AssignTicket::class)->execute([
            'ticket_id' => $ticket->id,
            'assignee_user_id' => $invalidAssignee->id,
            'expected_version' => $ticket->version,
        ], $admin))->toThrow(ValidationException::class);

        $fresh = Ticket::withoutGlobalScopes()->findOrFail($ticket->id);
        expect($fresh->assignee_user_id)->toBeNull()
            ->and($fresh->version)->toBe(0)
            ->and($fresh->department_id)->toBe($department->id)
            ->and($fresh->customer_id)->toBe($ticket->customer_id);
    }
});

it('rejects stale assignment updates and preserves ticket integrity', function () {
    $admin = ($this->makeActor)('Admin');
    $department = Department::factory()->create();
    $originalAssignee = ($this->makeAgent)($department);
    $newAssignee = ($this->makeAgent)($department);
    $ticket = ($this->makeTicket)($department, $originalAssignee);
    $originalVersion = $ticket->version;
    $originalCustomerId = $ticket->customer_id;
    $originalDepartmentId = $ticket->department_id;

    Ticket::withoutGlobalScopes()->whereKey($ticket->id)->update(['version' => $originalVersion + 1]);

    expect(fn () => app(AssignTicket::class)->execute([
        'ticket_id' => $ticket->id,
        'assignee_user_id' => $newAssignee->id,
        'expected_version' => $originalVersion,
    ], $admin))->toThrow(TicketConcurrencyException::class);

    $fresh = Ticket::withoutGlobalScopes()->findOrFail($ticket->id);

    expect($fresh->assignee_user_id)->toBe($originalAssignee->id)
        ->and($fresh->version)->toBe($originalVersion + 1)
        ->and($fresh->customer_id)->toBe($originalCustomerId)
        ->and($fresh->department_id)->toBe($originalDepartmentId);
});

it('records assignment history and dispatches TicketAssigned on initial assignment', function () {
    Event::fake([TicketAssigned::class]);

    $admin = ($this->makeActor)('Admin');
    $department = Department::factory()->create();
    $agent = ($this->makeAgent)($department);
    $ticket = ($this->makeTicket)($department);

    app(AssignTicket::class)->execute([
        'ticket_id' => $ticket->id,
        'assignee_user_id' => $agent->id,
        'expected_version' => $ticket->version,
    ], $admin);

    $activity = TicketActivity::query()->where('ticket_id', $ticket->id)->sole();

    expect($activity->event)->toBe('assignment_changed')
        ->and($activity->actor_user_id)->toBe($admin->id)
        ->and($activity->before)->toBe(['assignee_user_id' => null])
        ->and($activity->after)->toBe(['assignee_user_id' => $agent->id]);

    Event::assertDispatched(TicketAssigned::class, function (TicketAssigned $event) use ($ticket, $department, $agent, $admin): bool {
        return $event->ticketId === $ticket->id
            && $event->departmentId === $department->id
            && $event->assigneeUserId === $agent->id
            && $event->actorUserId === $admin->id;
    });
});

it('records reassignment history and dispatches TicketAssigned with previous and new assignee', function () {
    Event::fake([TicketAssigned::class]);

    $admin = ($this->makeActor)('Admin');
    $department = Department::factory()->create();
    $originalAssignee = ($this->makeAgent)($department);
    $newAssignee = ($this->makeAgent)($department);
    $ticket = ($this->makeTicket)($department, $originalAssignee);

    app(AssignTicket::class)->execute([
        'ticket_id' => $ticket->id,
        'assignee_user_id' => $newAssignee->id,
        'expected_version' => $ticket->version,
    ], $admin);

    $activity = TicketActivity::query()->where('ticket_id', $ticket->id)->sole();

    expect($activity->event)->toBe('assignment_changed')
        ->and($activity->actor_user_id)->toBe($admin->id)
        ->and($activity->before)->toBe(['assignee_user_id' => $originalAssignee->id])
        ->and($activity->after)->toBe(['assignee_user_id' => $newAssignee->id]);

    Event::assertDispatched(TicketAssigned::class, function (TicketAssigned $event) use ($ticket, $department, $newAssignee, $admin): bool {
        return $event->ticketId === $ticket->id
            && $event->departmentId === $department->id
            && $event->assigneeUserId === $newAssignee->id
            && $event->actorUserId === $admin->id;
    });
});
