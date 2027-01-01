<?php

use App\Actions\CreateTicket;
use App\Actions\RegisterCustomer;
use App\Enums\CustomerAccountStatus;
use App\Enums\TicketStatus;
use App\Filament\Customer\Pages\CustomerRegister;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Department;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Exceptions\RoleDoesNotExist;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    Permission::findOrCreate('create-ticket', 'web');

    foreach (['Admin', 'Supervisor', 'Agent', 'Customer'] as $roleName) {
        $role = Role::findOrCreate($roleName, 'web');
        $role->givePermissionTo('create-ticket');
    }

    $this->makeCustomerAccount = function (
        CustomerAccountStatus $status,
        bool $userActive = true
    ): array {
        $customer = Customer::factory()->create();
        $user = User::factory()->create(['active' => $userActive]);
        $user->assignRole('Customer');

        $factory = CustomerAccount::factory();

        if ($status === CustomerAccountStatus::Active) {
            $approver = User::factory()->create(['active' => true]);
            $approver->assignRole('Admin');

            $factory = $factory->active($approver);
        } else {
            $factory = $factory->pending();
        }

        $account = $factory->create([
            'user_id' => $user->id,
            'customer_id' => $customer->id,
        ]);

        return [$customer, $user, $account];
    };

    $this->ticketData = function (Customer $customer): array {
        return [
            'title' => 'Cannot sign in',
            'description' => 'The customer cannot sign in.',
            'customer_id' => $customer->id,
            'department_id' => Department::factory()->create()->id,
            'priority' => 'Medium',
            'due_date' => now()->addDays(3)->toDateString(),
        ];
    };
});

it('allows guests to access the customer register page', function () {
    $this->get('/customer/register')->assertOk();
});

it('registers a guest through the customer page and leaves the pending account unauthenticated', function () {
    Filament::setCurrentPanel(Filament::getPanel('customer'));

    $email = 'page-register@example.test';

    Livewire::test(CustomerRegister::class)
        ->set('data.name', 'Page Registered Customer')
        ->set('data.email', $email)
        ->set('data.password', 'correct-horse-battery-staple')
        ->set('data.passwordConfirmation', 'correct-horse-battery-staple')
        ->set('data.contact_identity', $email)
        ->set('data.contact_details', [
            'email' => $email,
            'phone' => '+1-555-0100',
        ])
        ->call('register')
        ->assertHasNoFormErrors()
        ->assertRedirect(filament()->getLoginUrl());

    $user = User::query()->where('email', $email)->sole();
    $customer = Customer::withoutGlobalScopes()->where('contact_identity', $email)->sole();
    $account = CustomerAccount::query()->where('user_id', $user->id)->sole();

    expect($user->getRoleNames()->all())->toBe(['Customer'])
        ->and($user->active)->toBeTrue()
        ->and($account->customer_id)->toBe($customer->id)
        ->and($account->status)->toBe(CustomerAccountStatus::Pending)
        ->and($account->approved_by_user_id)->toBeNull()
        ->and($account->approved_at)->toBeNull();

    $this->assertGuest();
});

it('creates exactly one customer, customer user, and pending account through public registration', function () {
    $email = 'registering-customer@example.test';

    app(RegisterCustomer::class)->execute([
        'name' => 'Registering Customer',
        'email' => $email,
        'password' => 'correct-horse-battery-staple',
        'contact_identity' => $email,
        'contact_details' => [
            'email' => $email,
            'phone' => '+1-555-0100',
        ],
    ]);

    $user = User::query()->where('email', $email)->sole();
    $customer = Customer::withoutGlobalScopes()->where('contact_identity', $email)->sole();
    $account = CustomerAccount::query()->where('user_id', $user->id)->sole();

    expect(Customer::withoutGlobalScopes()->count())->toBe(1)
        ->and(User::query()->count())->toBe(1)
        ->and(CustomerAccount::query()->count())->toBe(1)
        ->and($user->getRoleNames()->all())->toBe(['Customer'])
        ->and($user->active)->toBeTrue()
        ->and($account->customer_id)->toBe($customer->id)
        ->and($account->status)->toBe(CustomerAccountStatus::Pending)
        ->and($account->approved_by_user_id)->toBeNull()
        ->and($account->approved_at)->toBeNull();
});

it('does not grant a staff role during public registration', function (string $staffRole) {
    $email = strtolower($staffRole).'-injection@example.test';

    $payload = [
        'name' => 'Role Injection Customer',
        'email' => $email,
        'password' => 'correct-horse-battery-staple',
        'contact_identity' => $email,
        'contact_details' => [
            'email' => $email,
        ],
        'role' => $staffRole,
    ];

    try {
        app(RegisterCustomer::class)->execute($payload);
    } catch (ValidationException) {
        expect(User::query()->where('email', $email)->exists())->toBeFalse();

        return;
    }

    $user = User::query()->where('email', $email)->sole();

    expect($user->getRoleNames()->all())->toBe(['Customer'])
        ->and($user->hasAnyRole(['Admin', 'Supervisor', 'Agent']))->toBeFalse();
})->with([['Admin'], ['Supervisor'], ['Agent']]);

it('denies customer panel access and ticket submission for a pending account even when user is active', function () {
    [$customer, $user] = ($this->makeCustomerAccount)(CustomerAccountStatus::Pending, true);

    $this->actingAs($user);

    $this->get('/customer')->assertForbidden();

    expect(fn () => app(CreateTicket::class)->execute(
        ($this->ticketData)($customer),
        $user
    ))->toThrow(AuthorizationException::class);
});

it('allows an active customer with an active user to access the panel and create a New ticket', function () {
    [$customer, $user] = ($this->makeCustomerAccount)(CustomerAccountStatus::Active, true);

    $this->actingAs($user);

    $this->get('/customer')->assertOk();

    $ticket = app(CreateTicket::class)->execute(
        ($this->ticketData)($customer),
        $user
    );

    expect($ticket->status)->toBe(TicketStatus::New)
        ->and($ticket->customer_id)->toBe($customer->id)
        ->and($ticket->created_by_user_id)->toBe($user->id)
        ->and($ticket->assignee_user_id)->toBeNull();
});

it('denies an inactive user even when the customer account is active', function () {
    [$customer, $user] = ($this->makeCustomerAccount)(CustomerAccountStatus::Active, false);

    $this->actingAs($user);

    $this->get('/customer')->assertForbidden();

    expect(fn () => app(CreateTicket::class)->execute(
        ($this->ticketData)($customer),
        $user
    ))->toThrow(AuthorizationException::class);
});

it('saves nothing when the customer role cannot be assigned during registration', function () {
    Role::findByName('Customer')->delete();

    expect(fn () => app(RegisterCustomer::class)->execute([
        'name' => 'Rolled Back Customer',
        'email' => 'rolled-back@example.test',
        'password' => 'correct-horse-battery-staple',
        'contact_identity' => 'rolled-back@example.test',
        'contact_details' => ['email' => 'rolled-back@example.test'],
    ]))->toThrow(RoleDoesNotExist::class);

    expect(User::query()->count())->toBe(0)
        ->and(Customer::withoutGlobalScopes()->count())->toBe(0)
        ->and(CustomerAccount::query()->count())->toBe(0);
});
