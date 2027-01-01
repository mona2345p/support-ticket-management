<?php

use App\Actions\DeleteDepartment;
use App\Actions\ManageDepartmentMembership;
use App\Enums\TicketStatus;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Support\Facades\DB;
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

    // SQLite drops row locks from its SQL, so mark them with a comment to make them visible.
    $this->recordLocks = function (callable $callback): array {
        $connection = DB::connection();
        $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar
        {
            protected function compileLock(Builder $query, $value): string
            {
                return $value === true ? '/* for update */' : '/* for share */';
            }
        });

        $outerLevel = DB::transactionLevel();
        $locks = [];

        DB::listen(function (QueryExecuted $query) use (&$locks, $outerLevel): void {
            if (preg_match('/from "(\w+)".*\/\* for (update|share) \*\//', $query->sql, $matches) === 1) {
                $locks[] = [$matches[1], $matches[2], DB::transactionLevel() - $outerLevel];
            }
        });

        $callback();

        return $locks;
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

it('refuses to leave an Agent without a department', function () {
    $admin = ($this->makeUser)('Admin');
    $agent = ($this->makeUser)('Agent');
    $department = Department::factory()->create();
    $agent->departments()->attach($department);

    expect(fn () => app(ManageDepartmentMembership::class)->execute($agent, [], $admin))
        ->toThrow(function (ValidationException $exception): void {
            expect($exception->errors())->toHaveKey('department_ids');
        });

    expect($agent->departments()->pluck('departments.id')->all())->toBe([$department->id]);
});

it('allows a Supervisor to have no departments', function () {
    $admin = ($this->makeUser)('Admin');
    $supervisor = ($this->makeUser)('Supervisor');
    $supervisor->departments()->attach(Department::factory()->create());

    app(ManageDepartmentMembership::class)->execute($supervisor, [], $admin);

    expect($supervisor->departments()->count())->toBe(0);
});

it('refuses to remove a department that has open tickets of the Agent and changes nothing', function (TicketStatus $status) {
    $admin = ($this->makeUser)('Admin');
    $agent = ($this->makeUser)('Agent');
    [$kept, $removed, $added] = Department::factory()->count(3)->create();
    $agent->departments()->attach([$kept->id, $removed->id]);
    $ticket = Ticket::factory()->forDepartment($removed)->assignedTo($agent)->withStatus($status)->create();
    $ticketBefore = $ticket->fresh()->getAttributes();

    expect(fn () => app(ManageDepartmentMembership::class)->execute($agent, [$kept->id, $added->id], $admin))
        ->toThrow(function (ValidationException $exception): void {
            expect($exception->errors())->toHaveKey('department_ids');
        });

    expect($agent->departments()->pluck('departments.id')->all())->toEqualCanonicalizing([$kept->id, $removed->id])
        ->and($agent->fresh()->getRoleNames()->all())->toBe(['Agent'])
        ->and($ticket->fresh()->getAttributes())->toBe($ticketBefore);
})->with([
    'new' => [TicketStatus::New],
    'in progress' => [TicketStatus::InProgress],
    'pending response' => [TicketStatus::PendingResponse],
]);

it('allows removing a department when the Agent has open tickets only in kept departments', function () {
    $admin = ($this->makeUser)('Admin');
    $agent = ($this->makeUser)('Agent');
    [$kept, $removed] = Department::factory()->count(2)->create();
    $agent->departments()->attach([$kept->id, $removed->id]);
    Ticket::factory()->forDepartment($kept)->assignedTo($agent)->create();
    Ticket::factory()->forDepartment($removed)->assignedTo($agent)->withStatus(TicketStatus::Resolved)->create();
    Ticket::factory()->forDepartment($removed)->assignedTo($agent)->withStatus(TicketStatus::Closed)->create();

    app(ManageDepartmentMembership::class)->execute($agent, [$kept->id], $admin);

    expect($agent->departments()->pluck('departments.id')->all())->toBe([$kept->id]);
});

it('locks the selected departments after the member', function () {
    $admin = ($this->makeUser)('Admin');
    $agent = ($this->makeUser)('Agent');
    [$first, $second] = Department::factory()->count(2)->create();
    $agent->departments()->attach($first);

    $locks = ($this->recordLocks)(
        fn () => app(ManageDepartmentMembership::class)->execute($agent, [$second->id], $admin)
    );

    expect($locks)->toBe([
        ['users', 'update', 1],
        ['departments', 'share', 1],
        ['tickets', 'update', 1],
    ]);
});

it('refuses a membership whose department is deleted after validation', function () {
    $admin = ($this->makeUser)('Admin');
    $agent = ($this->makeUser)('Agent');
    [$kept, $deleted] = Department::factory()->count(2)->create();
    $agent->departments()->attach($kept);

    // The department is deleted right after its ID is validated, before it is locked.
    DB::listen(function (QueryExecuted $query) use ($deleted): void {
        if (
            str_starts_with($query->sql, 'select count(*) as "aggregate" from "departments"')
            && in_array($deleted->id, $query->bindings)
        ) {
            DB::table('departments')->where('id', $deleted->id)->delete();
        }
    });

    expect(fn () => app(ManageDepartmentMembership::class)->execute($agent, [$kept->id, $deleted->id], $admin))
        ->toThrow(function (ValidationException $exception): void {
            expect($exception->errors())->toBe(['department_ids.1' => ['This department no longer exists.']]);
        });

    expect($agent->departments()->pluck('departments.id')->all())->toBe([$kept->id]);
});

it('refuses to delete the only department of an Agent', function (bool $active) {
    $admin = ($this->makeUser)('Admin');
    $agent = ($this->makeUser)('Agent', $active);
    $otherAgent = ($this->makeUser)('Agent');
    [$department, $other] = Department::factory()->count(2)->create();
    $agent->departments()->attach($department);
    $otherAgent->departments()->attach([$department->id, $other->id]);

    expect(fn () => app(DeleteDepartment::class)->execute($department, $admin))
        ->toThrow(function (ValidationException $exception): void {
            expect($exception->errors())->toHaveKey('agents');
        });

    expect($department->fresh())->not->toBeNull()
        ->and($agent->departments()->pluck('departments.id')->all())->toBe([$department->id])
        ->and($otherAgent->departments()->count())->toBe(2);
})->with([
    'active agent' => [true],
    'inactive agent' => [false],
]);

it('deletes a department when every Agent in it has another one', function () {
    $admin = ($this->makeUser)('Admin');
    $agent = ($this->makeUser)('Agent');
    $supervisor = ($this->makeUser)('Supervisor');
    [$department, $other] = Department::factory()->count(2)->create();
    $agent->departments()->attach([$department->id, $other->id]);
    $supervisor->departments()->attach($department);

    app(DeleteDepartment::class)->execute($department, $admin);

    expect($department->fresh())->toBeNull()
        ->and($agent->departments()->pluck('departments.id')->all())->toBe([$other->id])
        ->and($supervisor->departments()->count())->toBe(0);
});

it('refuses to delete the last of two departments of an Agent', function () {
    $admin = ($this->makeUser)('Admin');
    $agent = ($this->makeUser)('Agent');
    [$first, $second] = Department::factory()->count(2)->create();
    $agent->departments()->attach([$first->id, $second->id]);

    app(DeleteDepartment::class)->execute($first, $admin);

    expect(fn () => app(DeleteDepartment::class)->execute($second, $admin))
        ->toThrow(ValidationException::class);

    expect($agent->departments()->pluck('departments.id')->all())->toBe([$second->id]);
});

it('refuses to delete a department with a ticket in any status', function (TicketStatus $status) {
    $admin = ($this->makeUser)('Admin');
    $department = Department::factory()->create();
    $ticket = Ticket::factory()->forDepartment($department)->withStatus($status)->create();

    expect(fn () => app(DeleteDepartment::class)->execute($department, $admin))
        ->toThrow(function (ValidationException $exception): void {
            expect($exception->errors())->toHaveKey('tickets');
        });

    expect($department->fresh())->not->toBeNull()
        ->and(Ticket::withoutGlobalScopes()->whereKey($ticket->id)->exists())->toBeTrue();
})->with([
    'new' => [TicketStatus::New],
    'closed' => [TicketStatus::Closed],
]);

it('lets only an active Admin delete a department', function (?string $role, bool $active) {
    $department = Department::factory()->create();
    $actor = $role === null ? null : ($this->makeUser)($role, $active);

    expect(fn () => app(DeleteDepartment::class)->execute($department, $actor))
        ->toThrow(AuthorizationException::class);

    expect(Department::withoutGlobalScopes()->whereKey($department->id)->exists())->toBeTrue();
})->with([
    'nobody signed in' => [null, true],
    'supervisor' => ['Supervisor', true],
    'agent' => ['Agent', true],
    'customer' => ['Customer', true],
    'inactive admin' => ['Admin', false],
]);

it('refuses to delete a department that gains a member before it is locked', function () {
    $admin = ($this->makeUser)('Admin');
    $agent = ($this->makeUser)('Agent');
    [$department, $other] = Department::factory()->count(2)->create();
    $agent->departments()->attach($other);
    $joined = false;

    // The Admin is loaded for locking only after the members are first read.
    User::retrieved(function () use ($agent, $department, &$joined): void {
        if (! $joined) {
            $joined = true;
            $agent->departments()->attach($department);
        }
    });

    expect(fn () => app(DeleteDepartment::class)->execute($department, $admin))
        ->toThrow(function (ValidationException $exception): void {
            expect($exception->errors())->toHaveKey('members');
        });

    expect($joined)->toBeTrue()
        ->and($department->fresh())->not->toBeNull();
});

it('locks the users before the department when deleting it', function () {
    $admin = ($this->makeUser)('Admin');
    $agent = ($this->makeUser)('Agent');
    [$department, $other] = Department::factory()->count(2)->create();
    $agent->departments()->attach([$department->id, $other->id]);

    $locks = ($this->recordLocks)(fn () => app(DeleteDepartment::class)->execute($department, $admin));

    expect($locks)->toBe([
        ['users', 'update', 1],
        ['departments', 'update', 1],
        ['department_user', 'update', 1],
        ['tickets', 'share', 1],
        ['department_user', 'share', 1],
    ]);
});

it('refuses a membership change by an Admin who lost access after being loaded', function (string $change, string $departments) {
    $admin = ($this->makeUser)('Admin');
    $agent = ($this->makeUser)('Agent');
    [$current, $requested] = Department::factory()->count(2)->create();
    $agent->departments()->attach($current);

    expect($admin->getRoleNames()->all())->toBe(['Admin']);

    $currentAdmin = User::query()->findOrFail($admin->id);

    match ($change) {
        'deactivated' => $currentAdmin->forceFill(['active' => false])->save(),
        'demoted' => $currentAdmin->syncRoles(['Supervisor']),
        'deleted' => $currentAdmin->delete(),
    };

    $departmentIds = $departments === 'valid' ? [$requested->id] : [$requested->id + 1000];

    expect(fn () => app(ManageDepartmentMembership::class)->execute($agent, $departmentIds, $admin))
        ->toThrow(AuthorizationException::class);

    expect($agent->departments()->allRelatedIds()->all())->toBe([$current->id]);
})->with(['deactivated', 'demoted', 'deleted'])->with(['valid', 'invalid']);

it('locks the Admin and the member together in ID order', function (bool $adminCreatedFirst) {
    $admin = $adminCreatedFirst ? ($this->makeUser)('Admin') : null;
    $agent = ($this->makeUser)('Agent');
    $admin ??= ($this->makeUser)('Admin');
    [$first, $second] = Department::factory()->count(2)->create();
    $agent->departments()->attach($first);
    $queries = [];

    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $locks = ($this->recordLocks)(
        fn () => app(ManageDepartmentMembership::class)->execute($agent, [$second->id], $admin)
    );

    $ids = collect([$admin->id, $agent->id])->sort()->implode(', ');

    expect($queries[0])->toContain('from "users"', "in ({$ids})", 'order by "id" asc', '/* for update */')
        ->and(array_column($locks, 0))->toBe(['users', 'departments', 'tickets']);
})->with([
    'admin has the lower id' => [true],
    'admin has the higher id' => [false],
]);

it('saves departments without a second Admin check only for an Agent', function (string $role) {
    $member = ($this->makeUser)($role);
    $department = Department::factory()->create();

    expect(fn () => app(ManageDepartmentMembership::class)->saveForAuthorizedRoleChange($member, [$department->id]))
        ->toThrow(AuthorizationException::class);

    expect($member->departments()->allRelatedIds()->all())->toBe([]);
})->with(['Admin', 'Supervisor', 'Customer']);
