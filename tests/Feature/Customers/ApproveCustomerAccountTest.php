<?php

use App\Actions\ApproveCustomerAccount;
use App\Enums\CustomerAccountStatus;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    foreach (['Admin', 'Supervisor', 'Agent', 'Customer'] as $roleName) {
        Role::findOrCreate($roleName, 'web');
    }

    $this->makeActor = function (string $role, bool $active = true): User {
        $user = User::factory()->create(['active' => $active]);
        $user->assignRole($role);

        return $user;
    };

    $this->makePendingAccount = function (): array {
        $customer = Customer::factory()->create();
        $user = User::factory()->create(['active' => true]);
        $user->assignRole('Customer');

        $account = CustomerAccount::factory()->pending()->create([
            'user_id' => $user->id,
            'customer_id' => $customer->id,
        ]);

        return [$customer, $user, $account];
    };
});

it('activates a pending customer account and records approver and timestamp', function () {
    $admin = ($this->makeActor)('Admin');
    [, $user, $account] = ($this->makePendingAccount)();

    $approved = app(ApproveCustomerAccount::class)->execute($account, $admin);

    expect($approved->status)->toBe(CustomerAccountStatus::Active)
        ->and($approved->approved_by_user_id)->toBe($admin->id)
        ->and($approved->approved_at)->not->toBeNull()
        ->and($account->fresh()->status)->toBe(CustomerAccountStatus::Active)
        ->and($account->fresh()->approved_by_user_id)->toBe($admin->id)
        ->and($account->fresh()->approved_at)->not->toBeNull()
        ->and($user->fresh()->active)->toBeTrue()
        ->and($user->fresh()->getRoleNames()->all())->toBe(['Customer'])
        ->and($account->fresh()->user_id)->toBe($user->id)
        ->and($account->fresh()->customer_id)->toBe($approved->customer_id);
});

it('denies customer account approval to unauthorized or inactive actors', function (string $role, bool $active) {
    $actor = ($this->makeActor)($role, $active);
    [, $user, $account] = ($this->makePendingAccount)();

    expect(fn () => app(ApproveCustomerAccount::class)->execute($account, $actor))
        ->toThrow(AuthorizationException::class);

    expect($account->fresh()->status)->toBe(CustomerAccountStatus::Pending)
        ->and($account->fresh()->approved_by_user_id)->toBeNull()
        ->and($account->fresh()->approved_at)->toBeNull()
        ->and($user->fresh()->active)->toBeTrue()
        ->and($user->fresh()->getRoleNames()->all())->toBe(['Customer']);
})->with([
    'supervisor' => ['Supervisor', true],
    'agent' => ['Agent', true],
    'customer' => ['Customer', true],
    'inactive admin' => ['Admin', false],
]);

it('leaves an already active account unchanged', function () {
    $originalApprover = ($this->makeActor)('Admin');
    $admin = ($this->makeActor)('Admin');
    $customer = Customer::factory()->create();
    $user = User::factory()->create(['active' => true]);
    $user->assignRole('Customer');

    $account = CustomerAccount::factory()->active($originalApprover)->create([
        'user_id' => $user->id,
        'customer_id' => $customer->id,
    ]);

    $originalApprovedAt = $account->approved_at;

    $approved = app(ApproveCustomerAccount::class)->execute($account, $admin);

    expect($approved->status)->toBe(CustomerAccountStatus::Active)
        ->and($approved->approved_by_user_id)->toBe($originalApprover->id)
        ->and($approved->approved_at?->equalTo($originalApprovedAt))->toBeTrue()
        ->and($account->fresh()->approved_by_user_id)->toBe($originalApprover->id)
        ->and($account->fresh()->approved_at?->equalTo($originalApprovedAt))->toBeTrue()
        ->and($user->fresh()->active)->toBeTrue()
        ->and($user->fresh()->getRoleNames()->all())->toBe(['Customer'])
        ->and($account->fresh()->user_id)->toBe($user->id)
        ->and($account->fresh()->customer_id)->toBe($customer->id);
});
