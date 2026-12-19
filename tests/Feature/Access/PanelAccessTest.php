<?php

use App\Enums\CustomerAccountStatus;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\User;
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

    $this->makeCustomer = function (User $user, CustomerAccountStatus $status, bool $active = true): void {
        $approver = User::factory()->create(['active' => true]);

        $account = CustomerAccount::factory()->create([
            'user_id' => $user->id,
            'customer_id' => Customer::factory()->create()->id,
            'status' => $status,
            'approved_by_user_id' => $status === CustomerAccountStatus::Pending ? null : $approver->id,
            'approved_at' => $status === CustomerAccountStatus::Pending ? null : now(),
        ]);

        $user->forceFill(['active' => $active])->save();
        $user->setRelation('customerAccount', $account->fresh());
    };
});

it('allows each role to access only its own panel dashboard', function (string $role, string $panelId) {
    $user = ($this->makeUser)($role);

    if ($role === 'Customer') {
        ($this->makeCustomer)($user, CustomerAccountStatus::Active, true);
    }

    $this->actingAs($user);

    $this->get('/'.$panelId)->assertOk();
})->with([
    'admin' => ['Admin', 'admin'],
    'supervisor' => ['Supervisor', 'supervisor'],
    'agent' => ['Agent', 'agent'],
    'customer' => ['Customer', 'customer'],
]);

it('denies a Customer access to all staff panels with a neutral forbidden response', function (string $panelId) {
    $user = ($this->makeUser)('Customer');
    ($this->makeCustomer)($user, CustomerAccountStatus::Active, true);

    $this->actingAs($user);

    $this->get('/'.$panelId)->assertForbidden();
})->with([
    'admin' => ['admin'],
    'supervisor' => ['supervisor'],
    'agent' => ['agent'],
]);

it('denies staff roles access to other panels (including customer panel)', function (string $role, string $panelId) {
    $user = ($this->makeUser)($role);

    $this->actingAs($user);

    $this->get('/'.$panelId)->assertForbidden();
})->with([
    'admin to supervisor' => ['Admin', 'supervisor'],
    'admin to agent' => ['Admin', 'agent'],
    'admin to customer' => ['Admin', 'customer'],
    'supervisor to admin' => ['Supervisor', 'admin'],
    'supervisor to agent' => ['Supervisor', 'agent'],
    'supervisor to customer' => ['Supervisor', 'customer'],
    'agent to admin' => ['Agent', 'admin'],
    'agent to supervisor' => ['Agent', 'supervisor'],
    'agent to customer' => ['Agent', 'customer'],
]);

it('denies an inactive active-approved customer access to the customer panel', function () {
    $user = ($this->makeUser)('Customer', false);
    ($this->makeCustomer)($user, CustomerAccountStatus::Active, false);

    $this->actingAs($user);

    $this->get('/customer')->assertForbidden();
});

it('denies a pending active-user customer access to the customer panel', function () {
    $user = ($this->makeUser)('Customer', true);
    ($this->makeCustomer)($user, CustomerAccountStatus::Pending, true);

    $this->actingAs($user);

    $this->get('/customer')->assertForbidden();
});

it('denies a zero-role active user access to every panel by default', function (string $panelId) {
    $user = User::factory()->create(['active' => true]);

    $this->actingAs($user);

    $this->get('/'.$panelId)->assertForbidden();
})->with([
    'admin' => ['admin'],
    'supervisor' => ['supervisor'],
    'agent' => ['agent'],
    'customer' => ['customer'],
]);

it('allows guest access to the customer register page (pre-panel surface)', function () {
    $this->get('/customer/register')->assertOk();
});
