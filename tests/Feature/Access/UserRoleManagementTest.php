<?php

use App\Actions\AssignApplicationRole;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Ticket;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    foreach (['Admin', 'Supervisor', 'Agent', 'Customer'] as $roleName) {
        Role::findOrCreate($roleName, 'web');
    }
});

it('does not allow a user to have multiple application roles', function () {
    $user = User::factory()->create(['active' => true]);

    app(AssignApplicationRole::class)->execute($user, 'Admin');
    app(AssignApplicationRole::class)->execute($user, 'Agent');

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
