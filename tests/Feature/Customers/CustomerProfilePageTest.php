<?php

use App\Enums\CustomerAccountStatus;
use App\Filament\Customer\Pages\Profile;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    foreach (['Admin', 'Supervisor', 'Agent', 'Customer'] as $roleName) {
        Role::findOrCreate($roleName, 'web');
    }
});

it('loads and saves only the authenticated customer profile through the page', function () {
    $customer = Customer::factory()->create([
        'name' => 'Original Customer',
        'contact_identity' => 'original-customer@example.test',
        'contact_details' => [
            'email' => 'original-customer@example.test',
            'phone' => '+1-555-0100',
        ],
    ]);
    $user = User::factory()->create([
        'name' => 'Original User',
        'email' => 'original-customer@example.test',
        'active' => true,
    ]);
    $user->assignRole('Customer');
    $approver = User::factory()->create(['active' => true]);
    $approver->assignRole('Admin');
    $account = CustomerAccount::factory()->active($approver)->create([
        'user_id' => $user->id,
        'customer_id' => $customer->id,
    ]);

    $password = $user->password;

    Filament::setCurrentPanel(Filament::getPanel('customer'));
    $this->actingAs($user);

    Livewire::test(Profile::class)
        ->assertSchemaStateSet([
            'user.name' => 'Original User',
            'user.email' => 'original-customer@example.test',
            'customer.name' => 'Original Customer',
            'customer.contact_identity' => 'original-customer@example.test',
            'customer.contact_details' => [
                'email' => 'original-customer@example.test',
                'phone' => '+1-555-0100',
            ],
        ])
        ->set('data.user.name', 'Updated User')
        ->set('data.user.email', 'updated-customer@example.test')
        ->set('data.customer.name', 'Updated Customer')
        ->set('data.customer.contact_identity', 'updated-contact@example.test')
        ->set('data.customer.contact_details', [
            'email' => 'updated-customer@example.test',
            'phone' => '+1-555-0199',
        ])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified('Profile updated');

    $user = $user->fresh();
    $customer = $customer->fresh();
    $account = $account->fresh();

    expect($user->name)->toBe('Updated User')
        ->and($user->email)->toBe('updated-customer@example.test')
        ->and($user->password)->toBe($password)
        ->and($user->active)->toBeTrue()
        ->and($user->getRoleNames()->all())->toBe(['Customer'])
        ->and($customer->name)->toBe('Updated Customer')
        ->and($customer->contact_identity)->toBe('updated-contact@example.test')
        ->and($customer->contact_details)->toBe([
            'email' => 'updated-customer@example.test',
            'phone' => '+1-555-0199',
        ])
        ->and($account->status)->toBe(CustomerAccountStatus::Active)
        ->and($account->user_id)->toBe($user->id)
        ->and($account->customer_id)->toBe($customer->id)
        ->and($account->approved_by_user_id)->toBe($approver->id);
});
