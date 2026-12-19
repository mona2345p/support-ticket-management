<?php

use App\Actions\ManageDepartmentMembership;
use App\Models\Department;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    foreach (['Admin', 'Supervisor', 'Agent', 'Customer'] as $roleName) {
        Role::findOrCreate($roleName, 'web');
    }

    $this->makeUser = function (string $roleName, bool $active = true): User {
        $user = User::factory()->create(['active' => $active]);
        $user->assignRole($roleName);

        return $user;
    };
});

it('allows only admins to manage departments', function () {
    $admin = ($this->makeUser)('Admin');
    $supervisor = ($this->makeUser)('Supervisor');
    $agent = ($this->makeUser)('Agent');
    $department = Department::factory()->create(['name' => 'Support']);

    expect(Gate::forUser($admin)->allows('viewAny', Department::class))->toBeTrue()
        ->and(Gate::forUser($admin)->allows('create', Department::class))->toBeTrue()
        ->and(Gate::forUser($admin)->allows('update', $department))->toBeTrue()
        ->and(Gate::forUser($admin)->allows('delete', $department))->toBeTrue();

    expect(Gate::forUser($supervisor)->allows('create', Department::class))->toBeFalse()
        ->and(Gate::forUser($supervisor)->allows('update', $department))->toBeFalse()
        ->and(Gate::forUser($supervisor)->allows('delete', $department))->toBeFalse();

    expect(Gate::forUser($agent)->allows('create', Department::class))->toBeFalse()
        ->and(Gate::forUser($agent)->allows('update', $department))->toBeFalse()
        ->and(Gate::forUser($agent)->allows('delete', $department))->toBeFalse();
});

it('gives supervisors read-only access to their assigned departments only', function () {
    $assigned = Department::factory()->create(['name' => 'Billing']);
    $other = Department::factory()->create(['name' => 'Sales']);

    $supervisor = ($this->makeUser)('Supervisor');
    $supervisor->departments()->attach($assigned);

    $this->actingAs($supervisor);

    $visibleIds = Department::query()->pluck('id')->all();

    expect($visibleIds)->toContain($assigned->id)
        ->not->toContain($other->id)
        ->and(Gate::forUser($supervisor)->allows('view', $assigned))->toBeTrue()
        ->and(Gate::forUser($supervisor)->allows('view', $other))->toBeFalse()
        ->and(Gate::forUser($supervisor)->allows('update', $assigned))->toBeFalse()
        ->and(Gate::forUser($supervisor)->allows('delete', $assigned))->toBeFalse();
});

it('allows admins to manage supervisor department assignments while preserving valid staff memberships', function () {
    $admin = ($this->makeUser)('Admin');
    $supervisor = ($this->makeUser)('Supervisor');
    $billing = Department::factory()->create(['name' => 'Billing']);
    $sales = Department::factory()->create(['name' => 'Sales']);

    $this->actingAs($admin);

    // Admin-only department/supervisor assignment management (FR-033).
    $supervisor->departments()->sync([$billing->id, $sales->id]);

    $supervisor = $supervisor->fresh();
    expect($supervisor->departments()->pluck('departments.id')->sort()->values()->all())
        ->toBe([$billing->id, $sales->id]);

    // Staff membership must remain valid (SC-032): supervisor keeps only department memberships.
    $supervisor->departments()->sync([$sales->id]);
    $supervisor = $supervisor->fresh();

    expect($supervisor->hasRole('Supervisor'))->toBeTrue()
        ->and($supervisor->roles)->toHaveCount(1)
        ->and($supervisor->departments()->pluck('departments.id')->all())->toBe([$sales->id]);

    // Read-only for supervisor remains limited to assigned department.
    $this->actingAs($supervisor);
    expect(Department::query()->pluck('id')->all())->toBe([$sales->id]);
});

it('lets an admin replace a supervisor department membership set', function () {
    $admin = ($this->makeUser)('Admin');
    $supervisor = ($this->makeUser)('Supervisor');
    $removed = Department::factory()->create(['name' => 'Removed']);
    $retained = Department::factory()->create(['name' => 'Retained']);
    $added = Department::factory()->create(['name' => 'Added']);

    $supervisor->departments()->sync([$removed->id, $retained->id]);

    app(ManageDepartmentMembership::class)->execute(
        $supervisor,
        [$retained->id, $added->id],
        $admin
    );

    $membershipIds = $supervisor->fresh()->departments()->pluck('departments.id')->sort()->values()->all();

    expect($membershipIds)->toBe(collect([$retained->id, $added->id])->sort()->values()->all())
        ->and($membershipIds)->not->toContain($removed->id);
});

it('lets an admin manage agent department memberships', function () {
    $admin = ($this->makeUser)('Admin');
    $agent = ($this->makeUser)('Agent');
    $first = Department::factory()->create();
    $second = Department::factory()->create();

    app(ManageDepartmentMembership::class)->execute($agent, [$first->id, $second->id], $admin);

    expect($agent->fresh()->departments()->pluck('departments.id')->sort()->values()->all())
        ->toBe(collect([$first->id, $second->id])->sort()->values()->all());
});

it('rejects actors that are not active admins', function (string $role, bool $active) {
    $member = ($this->makeUser)('Supervisor');
    $existing = Department::factory()->create();
    $requested = Department::factory()->create();
    $member->departments()->sync([$existing->id]);

    $actor = ($this->makeUser)($role, $active);

    expect(fn () => app(ManageDepartmentMembership::class)->execute($member, [$requested->id], $actor))
        ->toThrow(AuthorizationException::class);

    expect($member->fresh()->departments()->pluck('departments.id')->all())->toBe([$existing->id]);
})->with([
    'supervisor' => ['Supervisor', true],
    'agent' => ['Agent', true],
    'customer' => ['Customer', true],
    'inactive admin' => ['Admin', false],
]);

it('rejects customer, admin, and zero-role member targets', function (string $case) {
    $admin = ($this->makeUser)('Admin');
    $department = Department::factory()->create();

    $member = match ($case) {
        'customer' => ($this->makeUser)('Customer'),
        'admin' => ($this->makeUser)('Admin'),
        'zero-role' => User::factory()->create(['active' => true]),
    };

    expect(fn () => app(ManageDepartmentMembership::class)->execute($member, [$department->id], $admin))
        ->toThrow(ValidationException::class);

    expect($member->fresh()->departments()->count())->toBe(0);
})->with(['customer', 'admin', 'zero-role']);

it('rejects a multi-role member target', function () {
    $admin = ($this->makeUser)('Admin');
    $department = Department::factory()->create();
    $member = User::factory()->create(['active' => true]);
    $member->assignRole('Supervisor');

    $roles = collect([
        Role::findByName('Supervisor'),
        Role::findByName('Agent'),
    ]);

    $simulated = false;

    User::retrieved(function (User $retrieved) use ($member, $roles, &$simulated): void {
        if ($simulated || (int) $retrieved->getKey() !== (int) $member->getKey()) {
            return;
        }

        $retrieved->setRelation('roles', $roles);
        $simulated = true;
    });

    expect(fn () => app(ManageDepartmentMembership::class)->execute($member, [$department->id], $admin))
        ->toThrow(ValidationException::class);

    expect($member->fresh()->departments()->count())->toBe(0);
});

it('rejects invalid department ids without changing existing memberships', function () {
    $admin = ($this->makeUser)('Admin');
    $supervisor = ($this->makeUser)('Supervisor');
    $existing = Department::factory()->create();

    $supervisor->departments()->sync([$existing->id]);

    $invalidIds = [$existing->id, ((int) Department::max('id')) + 1000];

    expect(fn () => app(ManageDepartmentMembership::class)->execute($supervisor, $invalidIds, $admin))
        ->toThrow(ValidationException::class);

    expect($supervisor->fresh()->departments()->pluck('departments.id')->all())->toBe([$existing->id]);
});
