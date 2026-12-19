<?php

use App\Enums\TicketStatus;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\TicketActivity;
use App\Models\User;
use App\Support\Access\AccessContext;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    foreach (['Admin', 'Supervisor', 'Agent', 'Customer'] as $roleName) {
        Role::findOrCreate($roleName, 'web');
    }
});

it('limits customer history to creation and status changes and strips staff-only payload fields centrally', function () {
    $customer = Customer::factory()->create();
    $customerUser = User::factory()->create(['active' => true]);
    $customerUser->assignRole('Customer');
    $approver = User::factory()->create();
    CustomerAccount::factory()->active($approver)->create([
        'user_id' => $customerUser->id,
        'customer_id' => $customer->id,
    ]);
    $customerUser = $customerUser->fresh();

    $department = Department::factory()->create();
    $creator = User::factory()->create(['active' => true]);
    $ticket = Ticket::factory()->create([
        'customer_id' => $customer->id,
        'department_id' => $department->id,
        'created_by_user_id' => $creator->id,
        'status' => TicketStatus::New,
    ]);

    $created = TicketActivity::factory()->create([
        'ticket_id' => $ticket->id,
        'actor_user_id' => $creator->id,
        'event' => 'created',
        'before' => null,
        'after' => [
            'status' => TicketStatus::New->value,
            'priority' => 'High',
            'customer_id' => $customer->id,
            'department_id' => $department->id,
            'assignee_user_id' => 999,
        ],
    ]);
    $statusChanged = TicketActivity::factory()->create([
        'ticket_id' => $ticket->id,
        'actor_user_id' => $creator->id,
        'event' => 'status_changed',
        'before' => ['status' => TicketStatus::New->value, 'assignee_user_id' => 999],
        'after' => ['status' => TicketStatus::InProgress->value, 'priority' => 'Critical'],
    ]);
    $assignmentChanged = TicketActivity::factory()->create([
        'ticket_id' => $ticket->id,
        'actor_user_id' => $creator->id,
        'event' => 'assignment_changed',
        'before' => ['assignee_user_id' => null],
        'after' => ['assignee_user_id' => 999],
    ]);
    $internalNote = TicketActivity::factory()->create([
        'ticket_id' => $ticket->id,
        'actor_user_id' => $creator->id,
        'event' => 'internal_note_added',
        'before' => null,
        'after' => ['body' => 'SECRET-INTERNAL'],
    ]);
    $priorityChanged = TicketActivity::factory()->create([
        'ticket_id' => $ticket->id,
        'actor_user_id' => $creator->id,
        'event' => 'priority_changed',
        'before' => ['priority' => 'Low'],
        'after' => ['priority' => 'High'],
    ]);
    $departmentChanged = TicketActivity::factory()->create([
        'ticket_id' => $ticket->id,
        'actor_user_id' => $creator->id,
        'event' => 'department_changed',
        'before' => ['department_id' => 1],
        'after' => ['department_id' => 2],
    ]);

    $this->actingAs($customerUser);

    $visibility = (new AccessContext($customerUser))->visibility();

    $visibleIds = $visibility->constrainTicketActivities(TicketActivity::query())
        ->orderBy('id')
        ->pluck('id')
        ->all();

    expect($visibleIds)->toBe([$created->id, $statusChanged->id])
        ->and($visibility->canViewTicketActivity($created))->toBeTrue()
        ->and($visibility->canViewTicketActivity($statusChanged))->toBeTrue()
        ->and($visibility->canViewTicketActivity($assignmentChanged))->toBeFalse()
        ->and($visibility->canViewTicketActivity($internalNote))->toBeFalse()
        ->and($visibility->canViewTicketActivity($priorityChanged))->toBeFalse()
        ->and($visibility->canViewTicketActivity($departmentChanged))->toBeFalse()
        ->and($visibility->sanitizeTicketActivityPayload($created->after))
        ->toBe(['status' => TicketStatus::New->value])
        ->and($visibility->sanitizeTicketActivityPayload($statusChanged->before))
        ->toBe(['status' => TicketStatus::New->value])
        ->and($visibility->sanitizeTicketActivityPayload($statusChanged->after))
        ->toBe(['status' => TicketStatus::InProgress->value])
        ->and($visibility->sanitizeTicketActivityPayload($assignmentChanged->after))
        ->toBeNull();

    $otherCustomer = Customer::factory()->create();
    $otherTicket = Ticket::factory()->create([
        'customer_id' => $otherCustomer->id,
        'department_id' => $department->id,
        'created_by_user_id' => $creator->id,
        'status' => TicketStatus::New,
    ]);
    $otherCreated = TicketActivity::factory()->create([
        'ticket_id' => $otherTicket->id,
        'actor_user_id' => $creator->id,
        'event' => 'created',
        'after' => ['status' => TicketStatus::New->value],
    ]);

    expect($visibility->constrainTicketActivities(TicketActivity::query())->pluck('id')->all())
        ->not->toContain($otherCreated->id)
        ->and($visibility->canViewTicketActivity($otherCreated))->toBeFalse();
});

it('keeps full ticket history visibility for staff contexts', function () {
    $department = Department::factory()->create();
    $admin = User::factory()->create(['active' => true]);
    $admin->assignRole('Admin');

    $customer = Customer::factory()->create();
    $ticket = Ticket::factory()->create([
        'customer_id' => $customer->id,
        'department_id' => $department->id,
        'created_by_user_id' => $admin->id,
        'status' => TicketStatus::New,
    ]);

    $assignmentChanged = TicketActivity::factory()->create([
        'ticket_id' => $ticket->id,
        'actor_user_id' => $admin->id,
        'event' => 'assignment_changed',
        'before' => ['assignee_user_id' => null],
        'after' => ['assignee_user_id' => 999],
    ]);

    $this->actingAs($admin);

    $visibility = (new AccessContext($admin))->visibility();

    expect($visibility->canViewTicketActivity($assignmentChanged))->toBeTrue()
        ->and($visibility->constrainTicketActivities(TicketActivity::query())->pluck('id')->all())
        ->toContain($assignmentChanged->id)
        ->and($visibility->sanitizeTicketActivityPayload($assignmentChanged->after))
        ->toBe(['assignee_user_id' => 999]);
});
