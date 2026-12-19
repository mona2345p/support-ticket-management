<?php

use App\Enums\CustomerAccountStatus;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Access\AccessContext;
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

    $this->makeCustomer = function (CustomerAccountStatus $status = CustomerAccountStatus::Active, bool $userActive = true): array {
        $customer = Customer::factory()->create();
        $user = User::factory()->create(['active' => $userActive]);
        $user->assignRole('Customer');
        $approver = User::factory()->create(['active' => true]);
        $approver->assignRole('Admin');

        $factory = $status === CustomerAccountStatus::Active
            ? CustomerAccount::factory()->active($approver)
            : CustomerAccount::factory()->pending();

        $account = $factory->create([
            'user_id' => $user->id,
            'customer_id' => $customer->id,
        ]);

        return [$customer, $user->fresh(), $account];
    };
});

it('allows only active admins to manage customers and denies other roles', function (string $role, bool $active, bool $expectedViewAny, bool $expectedManage) {
    $actor = ($this->makeUser)($role, $active);
    [$customer] = ($this->makeCustomer)();

    expect($actor->can('viewAny', Customer::class))->toBe($expectedViewAny)
        ->and($actor->can('create', Customer::class))->toBe($expectedManage)
        ->and($actor->can('update', $customer))->toBe($expectedManage)
        ->and($actor->can('delete', $customer))->toBeFalse();
})->with([
    'admin' => ['Admin', true, true, true],
    'inactive admin' => ['Admin', false, false, false],
    'supervisor' => ['Supervisor', true, true, false],
    'agent' => ['Agent', true, true, false],
    'customer' => ['Customer', true, false, false],
    'inactive customer' => ['Customer', false, false, false],
]);

it('preserves scoped customer visibility for supervisors and agents', function (string $role) {
    $actor = ($this->makeUser)($role);
    $ownDepartment = Department::factory()->create();
    $otherDepartment = Department::factory()->create();
    $actor->departments()->attach($ownDepartment);
    $actor = $actor->fresh();

    $inScope = Customer::factory()->create(['name' => 'In Scope']);
    $outOfScope = Customer::factory()->create(['name' => 'Out Of Scope']);
    Ticket::factory()->forCustomer($inScope)->forDepartment($ownDepartment)->create();
    Ticket::factory()->forCustomer($outOfScope)->forDepartment($otherDepartment)->create();

    if ($role === 'Agent') {
        Ticket::withoutGlobalScopes()
            ->where('customer_id', $inScope->id)
            ->update(['assignee_user_id' => $actor->id]);
    }

    $this->actingAs($actor);

    $context = new AccessContext($actor);
    $inScope = Customer::withoutGlobalScopes()->findOrFail($inScope->id);
    $outOfScope = Customer::withoutGlobalScopes()->findOrFail($outOfScope->id);

    expect($actor->can('viewAny', Customer::class))->toBeTrue()
        ->and($actor->can('view', $inScope))->toBeTrue()
        ->and($actor->can('view', $outOfScope))->toBeFalse()
        ->and($actor->can('create', Customer::class))->toBeFalse()
        ->and($actor->can('update', $inScope))->toBeFalse()
        ->and($context->visibility()->canViewCustomer($inScope))->toBeTrue()
        ->and($context->visibility()->canViewCustomer($outOfScope))->toBeFalse();
})->with(['Supervisor', 'Agent']);

it('allows customers to view only their own customer record and never manage customers', function () {
    [$ownCustomer, $customerUser] = ($this->makeCustomer)();
    [$otherCustomer] = ($this->makeCustomer)();

    expect($customerUser->can('viewAny', Customer::class))->toBeFalse()
        ->and($customerUser->can('view', $ownCustomer))->toBeTrue()
        ->and($customerUser->can('view', $otherCustomer))->toBeFalse()
        ->and($customerUser->can('create', Customer::class))->toBeFalse()
        ->and($customerUser->can('update', $ownCustomer))->toBeFalse()
        ->and($customerUser->can('delete', $ownCustomer))->toBeFalse();
});

it('denies inactive or pending customers from viewing their own customer record', function () {
    [$inactiveCustomer, $inactiveUser] = ($this->makeCustomer)(CustomerAccountStatus::Active, false);
    [$pendingCustomer, $pendingUser] = ($this->makeCustomer)(CustomerAccountStatus::Pending, true);

    expect($inactiveUser->can('view', $inactiveCustomer))->toBeFalse()
        ->and($pendingUser->can('view', $pendingCustomer))->toBeFalse();
});

it('keeps customer account management and approval admin-only', function (string $role, bool $active, bool $expected) {
    $actor = ($this->makeUser)($role, $active);
    [, , $account] = ($this->makeCustomer)();

    expect($actor->can('viewAny', CustomerAccount::class))->toBe($expected)
        ->and($actor->can('view', $account))->toBe($expected)
        ->and($actor->can('create', CustomerAccount::class))->toBe($expected)
        ->and($actor->can('update', $account))->toBe($expected)
        ->and($actor->can('approve', $account))->toBe($expected)
        ->and($actor->can('delete', $account))->toBeFalse();
})->with([
    'admin' => ['Admin', true, true],
    'inactive admin' => ['Admin', false, false],
    'supervisor' => ['Supervisor', true, false],
    'agent' => ['Agent', true, false],
    'customer' => ['Customer', true, false],
]);
