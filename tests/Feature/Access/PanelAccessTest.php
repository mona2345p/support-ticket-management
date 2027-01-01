<?php

use App\Enums\CustomerAccountStatus;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\User;
use Filament\Pages\Dashboard;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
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

it('redirects a Customer from every staff panel to the customer panel', function (string $panelId) {
    $user = ($this->makeUser)('Customer');
    ($this->makeCustomer)($user, CustomerAccountStatus::Active, true);

    $this->actingAs($user);

    $this->get('/'.$panelId)->assertRedirect('/customer');
})->with([
    'admin' => ['admin'],
    'supervisor' => ['supervisor'],
    'agent' => ['agent'],
]);

it('redirects staff roles from other panels to their own panel', function (string $role, string $panelId) {
    $user = ($this->makeUser)($role);

    $this->actingAs($user);

    $this->get('/'.$panelId)->assertRedirect('/'.strtolower($role));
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

it('sends guests to the login page of the panel they opened', function (string $panelId) {
    $this->get('/'.$panelId)->assertRedirect("/{$panelId}/login");
    $this->get("/{$panelId}/login")->assertOk();
})->with(['admin', 'supervisor', 'agent', 'customer']);

it('sends a signed-in user from the login page of another panel to their own panel', function (string $role, string $panelId) {
    $this->actingAs(($this->makeUser)($role));

    $this->get("/{$panelId}/login")->assertRedirect('/'.$panelId);
    $this->get('/'.$panelId)->assertRedirect('/'.strtolower($role));
})->with([
    'agent to admin' => ['Agent', 'admin'],
    'supervisor to customer' => ['Supervisor', 'customer'],
    'admin to agent' => ['Admin', 'agent'],
]);

it('redirects from a page inside another panel without showing it', function () {
    $this->actingAs(($this->makeUser)('Agent'));

    $this->get('/admin/users')->assertRedirect('/agent');
    $this->get('/agent')->assertOk();
});

it('keeps the forbidden response for JSON requests to another panel', function () {
    $this->actingAs(($this->makeUser)('Agent'));

    $this->getJson('/admin')->assertForbidden();
});

it('forbids Livewire requests from a user who lost access to the panel', function () {
    $user = ($this->makeUser)('Admin');
    $this->actingAs($user);

    $page = $this->get('/admin')->assertOk()->getContent();
    preg_match_all('/wire:snapshot="([^"]+)"/', $page, $matches);

    $snapshot = collect($matches[1])
        ->map(fn (string $encoded): string => html_entity_decode($encoded, ENT_QUOTES))
        ->sole(fn (string $decoded): bool => json_decode($decoded, true)['memo']['name'] === app('livewire.factory')->resolveComponentName(Dashboard::class));

    $sendLivewireRequest = function () use ($snapshot) {
        app('livewire')->flushState();

        return $this->call('POST', app(HandleRequests::class)->getUpdateUri(), server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_LIVEWIRE' => '1',
            'HTTP_ACCEPT' => '*/*',
        ], content: json_encode([
            '_token' => csrf_token(),
            'components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => []]],
        ]));
    };

    $sendLivewireRequest()->assertOk();

    $user->syncRoles(['Agent']);
    $this->actingAs($user->fresh());

    $sendLivewireRequest()->assertForbidden();
});
