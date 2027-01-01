<?php

use App\Actions\AssignApplicationRole;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    foreach (['Admin', 'Supervisor', 'Agent', 'Customer'] as $roleName) {
        Role::findOrCreate($roleName, 'web');
    }
});

it('preserves customer account and rejects direct conversion to a staff role', function (string $staffRole) {
    $customer = Customer::factory()->create();
    $user = User::factory()->create(['active' => true]);
    $user->assignRole('Customer');

    $approver = User::factory()->create(['active' => true]);
    $account = CustomerAccount::factory()->active($approver)->create([
        'user_id' => $user->id,
        'customer_id' => $customer->id,
    ]);

    $admin = User::factory()->create(['active' => true]);
    $admin->assignRole('Admin');
    $this->actingAs($admin);

    expect(fn () => app(AssignApplicationRole::class)->execute($user, $staffRole))
        ->toThrow(ValidationException::class);

    $user = $user->fresh();

    expect($user->roles)->toHaveCount(1)
        ->and($user->hasRole('Customer'))->toBeTrue()
        ->and($user->customerAccount)->not->toBeNull()
        ->and($user->customerAccount->is($account->fresh()))->toBeTrue()
        ->and($user->customerAccount->customer_id)->toBe($customer->id);
})->with([
    'admin' => ['Admin'],
    'supervisor' => ['Supervisor'],
    'agent' => ['Agent'],
]);
