<?php

use App\Actions\AssignApplicationRole;
use App\Enums\CustomerAccountStatus;
use App\Enums\TicketStatus;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\User;
use Filament\Facades\Filament;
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

    $this->actingAsAdmin = function (): User {
        $admin = User::factory()->create(['active' => true]);
        $admin->assignRole('Admin');
        $this->actingAs($admin);

        return $admin;
    };

    $this->makeStaffInDepartments = function (string $roleName, int $departmentCount = 2): array {
        $user = User::factory()->create(['active' => true]);
        $user->assignRole($roleName);
        $departments = Department::factory()->count($departmentCount)->create();
        $user->departments()->attach($departments->modelKeys());

        return [$user, $departments];
    };

    $this->linkCustomerAccount = function (User $user): CustomerAccount {
        return CustomerAccount::factory()
            ->active(User::factory()->create(['active' => true]))
            ->create(['user_id' => $user->id]);
    };
});

it('does not allow a user to have multiple application roles', function () {
    ($this->actingAsAdmin)();
    $user = User::factory()->create(['active' => true]);

    app(AssignApplicationRole::class)->execute($user, 'Admin');
    app(AssignApplicationRole::class)->execute($user, 'Agent', departmentIds: [Department::factory()->create()->id]);

    $user = $user->fresh();

    expect($user->roles)->toHaveCount(1)
        ->and($user->hasRole('Agent'))->toBeTrue()
        ->and($user->hasRole('Admin'))->toBeFalse();
});

it('prevents deactivated users from accessing panels and protected functionality', function (string $role, string $panelId) {
    $user = User::factory()->create(['active' => false]);
    $user->assignRole($role);

    if ($role === 'Customer') {
        $approver = User::factory()->create(['active' => true]);
        CustomerAccount::factory()->active($approver)->create([
            'user_id' => $user->id,
            'customer_id' => Customer::factory()->create()->id,
        ]);
        $user = $user->fresh();
    }

    $this->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel($panelId));

    $this->get('/'.$panelId)->assertForbidden();

    $ticket = Ticket::factory()->create();

    expect(Gate::forUser($user)->allows('viewAny', Ticket::class))->toBeFalse()
        ->and(Gate::forUser($user)->allows('view', $ticket))->toBeFalse();
})->with([
    'admin' => ['Admin', 'admin'],
    'supervisor' => ['Supervisor', 'supervisor'],
    'agent' => ['Agent', 'agent'],
    'customer' => ['Customer', 'customer'],
]);

it('clears department memberships when an Agent changes role', function (string $newRole) {
    ($this->actingAsAdmin)();
    [$agent] = ($this->makeStaffInDepartments)('Agent');

    if ($newRole === 'Customer') {
        ($this->linkCustomerAccount)($agent);
    }

    app(AssignApplicationRole::class)->execute($agent, $newRole);

    expect($agent->fresh()->getRoleNames()->all())->toBe([$newRole])
        ->and($agent->departments()->count())->toBe(0);
})->with(['Supervisor', 'Admin', 'Customer']);

it('clears department memberships when a Supervisor becomes an Admin or Customer', function (string $newRole) {
    ($this->actingAsAdmin)();
    [$supervisor] = ($this->makeStaffInDepartments)('Supervisor');

    if ($newRole === 'Customer') {
        ($this->linkCustomerAccount)($supervisor);
    }

    app(AssignApplicationRole::class)->execute($supervisor, $newRole);

    expect($supervisor->fresh()->getRoleNames()->all())->toBe([$newRole])
        ->and($supervisor->departments()->count())->toBe(0);
})->with(['Admin', 'Customer']);

it('keeps department memberships when a Supervisor becomes an Agent', function () {
    ($this->actingAsAdmin)();
    [$supervisor, $departments] = ($this->makeStaffInDepartments)('Supervisor');

    app(AssignApplicationRole::class)->execute($supervisor, 'Agent');

    expect($supervisor->fresh()->getRoleNames()->all())->toBe(['Agent'])
        ->and($supervisor->departments()->pluck('departments.id')->all())->toEqualCanonicalizing($departments->modelKeys());
});

it('keeps department memberships when the same role is assigned again', function (string $roleName) {
    ($this->actingAsAdmin)();
    [$user, $departments] = ($this->makeStaffInDepartments)($roleName);
    $ticket = Ticket::factory()->forDepartment($departments->first())->create([
        'assignee_user_id' => $roleName === 'Agent' ? $user->id : null,
    ]);
    $ticketBefore = $ticket->fresh()->getAttributes();

    app(AssignApplicationRole::class)->execute($user, $roleName);

    expect($user->fresh()->getRoleNames()->all())->toBe([$roleName])
        ->and($user->departments()->pluck('departments.id')->all())->toEqualCanonicalizing($departments->modelKeys())
        ->and($ticket->fresh()->getAttributes())->toBe($ticketBefore);
})->with(['Agent', 'Supervisor']);

it('refuses to change the role of an Agent with an open ticket and changes nothing', function (string $newRole, TicketStatus $status) {
    ($this->actingAsAdmin)();
    [$agent, $departments] = ($this->makeStaffInDepartments)('Agent');

    if ($newRole === 'Customer') {
        ($this->linkCustomerAccount)($agent);
    }

    $ticket = Ticket::factory()
        ->forDepartment($departments->first())
        ->assignedTo($agent)
        ->withStatus($status)
        ->create();
    $ticketBefore = $ticket->fresh()->getAttributes();

    expect(fn () => app(AssignApplicationRole::class)->execute($agent, $newRole))
        ->toThrow(function (ValidationException $exception): void {
            expect($exception->errors())->toHaveKey('role');
        });

    expect($agent->fresh()->getRoleNames()->all())->toBe(['Agent'])
        ->and($agent->departments()->pluck('departments.id')->all())->toEqualCanonicalizing($departments->modelKeys())
        ->and($ticket->fresh()->getAttributes())->toBe($ticketBefore);
})->with(['Supervisor', 'Admin', 'Customer'])->with([
    'new' => [TicketStatus::New],
    'in progress' => [TicketStatus::InProgress],
    'pending response' => [TicketStatus::PendingResponse],
]);

it('allows the role change only after every open ticket is reassigned', function () {
    ($this->actingAsAdmin)();
    [$agent, $departments] = ($this->makeStaffInDepartments)('Agent');
    $replacement = User::factory()->create(['active' => true]);
    $replacement->assignRole('Agent');
    $replacement->departments()->attach($departments->modelKeys());

    [$firstTicket, $secondTicket] = $departments
        ->map(fn (Department $department): Ticket => Ticket::factory()->forDepartment($department)->assignedTo($agent)->create())
        ->all();

    $firstTicket->forceFill(['assignee_user_id' => $replacement->id])->save();

    expect(fn () => app(AssignApplicationRole::class)->execute($agent, 'Supervisor'))
        ->toThrow(ValidationException::class);

    expect($agent->fresh()->getRoleNames()->all())->toBe(['Agent']);

    $secondTicket->forceFill(['assignee_user_id' => $replacement->id])->save();

    app(AssignApplicationRole::class)->execute($agent, 'Supervisor');

    expect($agent->fresh()->getRoleNames()->all())->toBe(['Supervisor'])
        ->and($firstTicket->fresh()->assignee_user_id)->toBe($replacement->id)
        ->and($secondTicket->fresh()->assignee_user_id)->toBe($replacement->id);
});

it('does not block a role change because of resolved or closed tickets', function (string $newRole, TicketStatus $status) {
    ($this->actingAsAdmin)();
    [$agent, $departments] = ($this->makeStaffInDepartments)('Agent');

    if ($newRole === 'Customer') {
        ($this->linkCustomerAccount)($agent);
    }

    $ticket = Ticket::factory()
        ->forDepartment($departments->first())
        ->assignedTo($agent)
        ->withStatus($status)
        ->create();
    $ticketBefore = $ticket->fresh()->getAttributes();

    app(AssignApplicationRole::class)->execute($agent, $newRole);

    expect($agent->fresh()->getRoleNames()->all())->toBe([$newRole])
        ->and($ticket->fresh()->getAttributes())->toBe($ticketBefore);
})->with(['Supervisor', 'Admin', 'Customer'])->with([
    'resolved' => [TicketStatus::Resolved],
    'closed' => [TicketStatus::Closed],
]);

it('allows only an active Admin to assign a role', function (?string $actorRole, bool $actorActive, ?string $currentRole, string $newRole) {
    $user = User::factory()->create(['active' => true]);

    if ($currentRole !== null) {
        $user->assignRole($currentRole);
    }

    if ($newRole === 'Customer') {
        ($this->linkCustomerAccount)($user);
    }

    if ($actorRole !== null) {
        $actor = User::factory()->create(['active' => $actorActive]);
        $actor->assignRole($actorRole);
        $this->actingAs($actor);
    }

    expect(fn () => app(AssignApplicationRole::class)->execute($user, $newRole))
        ->toThrow(AuthorizationException::class);

    expect($user->fresh()->getRoleNames()->all())->toBe($currentRole === null ? [] : [$currentRole]);
})->with([
    'nobody signed in' => [null, true],
    'supervisor' => ['Supervisor', true],
    'agent' => ['Agent', true],
    'customer' => ['Customer', true],
    'inactive admin' => ['Admin', false],
])->with([
    'agent to admin' => ['Agent', 'Admin'],
    'no role to agent' => [null, 'Agent'],
    'no role to customer' => [null, 'Customer'],
]);

it('checks the given actor instead of the signed-in user', function () {
    $admin = ($this->actingAsAdmin)();
    $supervisor = User::factory()->create(['active' => true]);
    $supervisor->assignRole('Supervisor');
    $user = User::factory()->create(['active' => true]);

    expect(fn () => app(AssignApplicationRole::class)->execute($user, 'Agent', $supervisor))
        ->toThrow(AuthorizationException::class);

    expect($user->fresh()->getRoleNames()->all())->toBe([]);

    $this->actingAs($supervisor);
    app(AssignApplicationRole::class)->execute($user, 'Agent', $admin, [Department::factory()->create()->id]);

    expect($user->fresh()->getRoleNames()->all())->toBe(['Agent']);
});

it('refuses to make a staff user a Customer without a linked account and changes nothing', function (string $roleName) {
    ($this->actingAsAdmin)();
    [$user, $departments] = ($this->makeStaffInDepartments)($roleName);

    expect(fn () => app(AssignApplicationRole::class)->execute($user, 'Customer'))
        ->toThrow(function (ValidationException $exception): void {
            expect($exception->errors())->toHaveKey('role');
        });

    expect($user->fresh()->getRoleNames()->all())->toBe([$roleName])
        ->and($user->departments()->pluck('departments.id')->all())->toEqualCanonicalizing($departments->modelKeys())
        ->and($user->customerAccount()->exists())->toBeFalse();
})->with(['Agent', 'Supervisor', 'Admin']);

it('makes a staff user with a pending account a Customer without changing the account', function () {
    ($this->actingAsAdmin)();
    [$agent] = ($this->makeStaffInDepartments)('Agent');
    $account = CustomerAccount::factory()->pending()->create(['user_id' => $agent->id]);
    $accountBefore = $account->fresh()->getAttributes();

    app(AssignApplicationRole::class)->execute($agent, 'Customer');

    expect($agent->fresh()->getRoleNames()->all())->toBe(['Customer'])
        ->and($account->fresh()->getAttributes())->toBe($accountBefore);
});

it('keeps an existing Customer without an account when the same role is assigned again', function () {
    ($this->actingAsAdmin)();
    $user = User::factory()->create(['active' => true]);
    $user->assignRole('Customer');

    app(AssignApplicationRole::class)->execute($user, 'Customer');

    expect($user->fresh()->getRoleNames()->all())->toBe(['Customer']);
});

it('gives a newly created user with a linked account the Customer role during registration', function (CustomerAccountStatus $status) {
    $user = User::factory()->create(['active' => true]);

    $status === CustomerAccountStatus::Active
        ? ($this->linkCustomerAccount)($user)
        : CustomerAccount::factory()->pending()->create(['user_id' => $user->id]);

    app(AssignApplicationRole::class)->assignCustomerRoleToNewUser($user);

    expect($user->fresh()->getRoleNames()->all())->toBe(['Customer']);
})->with([
    'pending' => [CustomerAccountStatus::Pending],
    'active' => [CustomerAccountStatus::Active],
]);

it('refuses to register a user who already existed', function () {
    $user = User::factory()->create(['active' => true]);
    ($this->linkCustomerAccount)($user);

    expect(fn () => app(AssignApplicationRole::class)->assignCustomerRoleToNewUser($user->fresh()))
        ->toThrow(AuthorizationException::class);

    expect($user->fresh()->getRoleNames()->all())->toBe([]);
});

it('refuses to register a user who already has a role', function (string $roleName) {
    $user = User::factory()->create(['active' => true]);
    $user->assignRole($roleName);
    ($this->linkCustomerAccount)($user);

    expect(fn () => app(AssignApplicationRole::class)->assignCustomerRoleToNewUser($user))
        ->toThrow(AuthorizationException::class);

    expect($user->fresh()->getRoleNames()->all())->toBe([$roleName]);
})->with(['Admin', 'Supervisor', 'Agent', 'Customer']);

it('refuses to register a new user without a linked account', function () {
    $user = User::factory()->create(['active' => true]);

    expect(fn () => app(AssignApplicationRole::class)->assignCustomerRoleToNewUser($user))
        ->toThrow(ValidationException::class);

    expect($user->fresh()->getRoleNames()->all())->toBe([]);
});

it('refuses an Admin who lost access after being loaded', function (string $change) {
    $admin = ($this->actingAsAdmin)();
    [$agent, $departments] = ($this->makeStaffInDepartments)('Agent');

    expect($admin->getRoleNames()->all())->toBe(['Admin']);

    $currentAdmin = User::query()->findOrFail($admin->id);

    match ($change) {
        'deactivated' => $currentAdmin->forceFill(['active' => false])->save(),
        'role changed' => $currentAdmin->syncRoles(['Supervisor']),
        'deleted' => $currentAdmin->delete(),
    };

    expect(fn () => app(AssignApplicationRole::class)->execute($agent, 'Supervisor', $admin))
        ->toThrow(AuthorizationException::class);

    expect($agent->fresh()->getRoleNames()->all())->toBe(['Agent'])
        ->and($agent->departments()->pluck('departments.id')->all())->toEqualCanonicalizing($departments->modelKeys());
})->with(['deactivated', 'role changed', 'deleted']);

it('locks the Admin and the user together before the account and tickets', function (bool $adminCreatedFirst) {
    $admin = $adminCreatedFirst ? ($this->actingAsAdmin)() : null;
    [$agent] = ($this->makeStaffInDepartments)('Agent');
    $admin ??= ($this->actingAsAdmin)();
    ($this->linkCustomerAccount)($agent);

    // SQLite drops row locks from its SQL, so mark them with a comment to make them visible.
    $connection = DB::connection();
    $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar
    {
        protected function compileLock(Builder $query, $value): string
        {
            return $value === true ? '/* for update */' : '';
        }
    });

    $outerLevel = DB::transactionLevel();
    $queries = [];

    DB::listen(function (QueryExecuted $query) use (&$queries, $outerLevel): void {
        $queries[] = [$query->sql, DB::transactionLevel() - $outerLevel];
    });

    app(AssignApplicationRole::class)->execute($agent, 'Customer', $admin);

    $ids = collect([$admin->id, $agent->id])->sort()->implode(', ');
    $locks = collect($queries)->filter(fn (array $query): bool => str_contains($query[0], '/* for update */'))->values();

    expect($queries[0][0])->toContain('from "users"', "in ({$ids})", 'order by "id" asc', '/* for update */')
        ->and($queries[0][1])->toBe(1)
        ->and($locks)->toHaveCount(3)
        ->and($locks[1][0])->toContain('from "customer_accounts"')
        ->and($locks[2][0])->toContain('from "tickets"');
})->with([
    'admin has the lower id' => [true],
    'admin has the higher id' => [false],
]);

it('refuses the Agent role without a department and changes nothing', function (?string $currentRole, ?array $departmentIds) {
    ($this->actingAsAdmin)();
    $user = User::factory()->create(['active' => true]);

    if ($currentRole !== null) {
        $user->assignRole($currentRole);
    }

    expect(fn () => app(AssignApplicationRole::class)->execute($user, 'Agent', departmentIds: $departmentIds))
        ->toThrow(function (ValidationException $exception): void {
            expect($exception->errors())->toHaveKey('department_ids');
        });

    expect($user->fresh()->getRoleNames()->all())->toBe($currentRole === null ? [] : [$currentRole])
        ->and($user->departments()->count())->toBe(0);
})->with([
    'no role' => [null],
    'supervisor' => ['Supervisor'],
    'admin' => ['Admin'],
])->with([
    'no departments given' => [null],
    'empty list' => [[]],
]);

it('saves the Agent role and its departments together', function (?string $currentRole) {
    ($this->actingAsAdmin)();
    $user = User::factory()->create(['active' => true]);
    $departments = Department::factory()->count(2)->create();

    if ($currentRole !== null) {
        $user->assignRole($currentRole);
    }

    app(AssignApplicationRole::class)->execute($user, 'Agent', departmentIds: $departments->modelKeys());

    expect($user->fresh()->getRoleNames()->all())->toBe(['Agent'])
        ->and($user->departments()->pluck('departments.id')->all())->toEqualCanonicalizing($departments->modelKeys());
})->with([
    'no role' => [null],
    'supervisor' => ['Supervisor'],
    'admin' => ['Admin'],
]);

it('lets an Admin change their own role to Agent', function () {
    $admin = ($this->actingAsAdmin)();
    $department = Department::factory()->create();

    app(AssignApplicationRole::class)->execute($admin, 'Agent', $admin, [$department->id]);

    expect($admin->fresh()->getRoleNames()->all())->toBe(['Agent'])
        ->and($admin->departments()->allRelatedIds()->all())->toBe([$department->id]);
});
