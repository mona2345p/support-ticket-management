<?php

use App\Actions\CreateTicket;
use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Department;
use App\Models\TicketActivity;
use App\Models\User;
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
});

it('prevents direct model updates to an existing ticket activity record', function () {
    $activity = TicketActivity::factory()->create([
        'event' => 'created',
        'before' => null,
        'after' => ['status' => TicketStatus::New->value],
    ]);

    $originalEvent = $activity->event;
    $originalAfter = $activity->after;
    $originalCreatedAt = $activity->created_at?->toDateTimeString();

    try {
        $activity->event = 'tampered';
        $activity->after = ['status' => TicketStatus::Closed->value];
        $activity->save();
    } catch (Throwable) {
        // Immutability may be enforced by throwing.
    }

    $fresh = TicketActivity::query()->findOrFail($activity->id);

    expect($fresh->event)->toBe($originalEvent)
        ->and($fresh->after)->toBe($originalAfter)
        ->and($fresh->created_at?->toDateTimeString())->toBe($originalCreatedAt);
});

it('prevents direct model deletion of an existing ticket activity record', function () {
    $activity = TicketActivity::factory()->create([
        'event' => 'status_changed',
    ]);

    try {
        $activity->delete();
    } catch (Throwable) {
        // Immutability may be enforced by throwing.
    }

    expect(TicketActivity::query()->whereKey($activity->id)->exists())->toBeTrue();
});

it('prevents query builder updates and deletes from bypassing ticket activity immutability', function () {
    $activity = TicketActivity::factory()->create([
        'event' => 'assignment_changed',
        'after' => ['assignee_user_id' => 10],
    ]);

    $originalEvent = $activity->event;
    $originalAfter = $activity->after;

    try {
        TicketActivity::query()->whereKey($activity->id)->update([
            'event' => 'hacked',
            'after' => json_encode(['assignee_user_id' => 999]),
        ]);
    } catch (Throwable) {
        // Immutability may be enforced by DB trigger/constraint.
    }

    $fresh = TicketActivity::query()->findOrFail($activity->id);

    expect($fresh->event)->toBe($originalEvent)
        ->and($fresh->after)->toBe($originalAfter);

    try {
        TicketActivity::query()->whereKey($activity->id)->delete();
    } catch (Throwable) {
        // Immutability may be enforced by DB trigger/constraint.
    }

    expect(TicketActivity::query()->whereKey($activity->id)->exists())->toBeTrue();
});

it('still creates ticket history through legitimate application flows', function () {
    $admin = User::factory()->create(['active' => true]);
    $admin->assignRole('Admin');

    $customerUser = User::factory()->create();
    $approver = User::factory()->create();
    $customer = Customer::factory()->create();
    CustomerAccount::factory()->active($approver)->create([
        'user_id' => $customerUser->id,
        'customer_id' => $customer->id,
    ]);
    $department = Department::factory()->create();

    $ticket = app(CreateTicket::class)->execute([
        'title' => 'Cannot print',
        'description' => 'Printer shows error.',
        'customer_id' => $customer->id,
        'department_id' => $department->id,
        'priority' => TicketPriority::Medium->value,
        'due_date' => now()->addDay()->toDateString(),
        'status' => TicketStatus::New->value,
    ], $admin);

    $activity = TicketActivity::query()->where('ticket_id', $ticket->id)->sole();

    expect($activity->event)->toBe('created')
        ->and($activity->actor_user_id)->toBe($admin->id)
        ->and($activity->ticket_id)->toBe($ticket->id);
});
