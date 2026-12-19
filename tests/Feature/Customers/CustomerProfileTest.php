<?php

use App\Actions\UpdateCustomerProfile;
use App\Enums\CustomerAccountStatus;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    foreach (['Admin', 'Supervisor', 'Agent', 'Customer'] as $roleName) {
        Role::findOrCreate($roleName, 'web');
    }

    $this->makeCustomer = function (
        bool $userActive = true,
        CustomerAccountStatus $status = CustomerAccountStatus::Active
    ): array {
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

        return [$customer, $user, $account];
    };

    $this->profilePayload = function (array $userOverrides = [], array $customerOverrides = []): array {
        $email = $userOverrides['email'] ?? fake()->unique()->safeEmail();

        return [
            'user' => array_merge([
                'name' => 'Updated Customer User',
                'email' => $email,
            ], $userOverrides),
            'customer' => array_merge([
                'name' => 'Updated Customer',
                'contact_identity' => $email,
                'contact_details' => [
                    'email' => $email,
                    'phone' => '+1-555-0199',
                ],
            ], $customerOverrides),
        ];
    };

    $this->profileState = function (
        User $user,
        Customer $customer,
        CustomerAccount $account
    ): array {
        $user = $user->fresh();
        $customer = $customer->fresh();
        $account = $account->fresh();

        return [
            'user' => $user->getAttributes(),
            'customer' => $customer->getAttributes(),
            'account' => $account->getAttributes(),
            'roles' => $user->getRoleNames()->sort()->values()->all(),
            'counts' => [
                User::query()->count(),
                Customer::query()->count(),
                CustomerAccount::query()->count(),
            ],
        ];
    };
});

it('updates only the authenticated customer own allowlisted fields', function () {
    [$customer, $user, $account] = ($this->makeCustomer)();
    $password = $user->password;

    app(UpdateCustomerProfile::class)->execute(
        ($this->profilePayload)(
            ['name' => 'Renamed Login User', 'email' => 'renamed-user@example.test'],
            [
                'name' => 'Renamed Customer Record',
                'contact_identity' => 'renamed-contact@example.test',
                'contact_details' => [
                    'email' => 'renamed-user@example.test',
                    'phone' => '+1-555-0123',
                ],
            ]
        ),
        $user
    );

    $user = $user->fresh();
    $customer = $customer->fresh();
    $account = $account->fresh();

    expect($user->name)->toBe('Renamed Login User')
        ->and($user->email)->toBe('renamed-user@example.test')
        ->and($user->password)->toBe($password)
        ->and($customer->name)->toBe('Renamed Customer Record')
        ->and($customer->contact_identity)->toBe('renamed-contact@example.test')
        ->and($customer->contact_details)->toBe([
            'email' => 'renamed-user@example.test',
            'phone' => '+1-555-0123',
        ])
        ->and($user->getRoleNames()->all())->toBe(['Customer'])
        ->and($user->active)->toBeTrue()
        ->and($account->status)->toBe(CustomerAccountStatus::Active)
        ->and($account->user_id)->toBe($user->id)
        ->and($account->customer_id)->toBe($customer->id)
        ->and(User::query()->count())->toBe(2)
        ->and(Customer::withoutGlobalScopes()->count())->toBe(1)
        ->and(CustomerAccount::query()->count())->toBe(1);
});

it('rejects forbidden profile fields and performs no partial update', function (string $path, mixed $value) {
    [$customer, $user, $account] = ($this->makeCustomer)();
    $before = ($this->profileState)($user, $customer, $account);

    $payload = ($this->profilePayload)([], [
        'name' => 'Should Not Persist',
    ]);
    Arr::set($payload, $path, $value);

    expect(fn () => app(UpdateCustomerProfile::class)->execute($payload, $user))
        ->toThrow(ValidationException::class);

    expect(($this->profileState)($user, $customer, $account))->toBe($before);
})->with([
    'role' => ['role', 'Admin'],
    'active state' => ['active', false],
    'account status' => ['status', CustomerAccountStatus::Pending->value],
    'user link' => ['user_id', 999999],
    'customer link' => ['customer_id', 999999],
    'customer account link' => ['customer_account_id', 999999],
    'approver' => ['approved_by_user_id', 999999],
    'approval timestamp' => ['approved_at', '2026-01-01 00:00:00'],
    'nested role' => ['user.role', 'Admin'],
    'nested active state' => ['user.active', false],
    'nested password' => ['user.password', 'replacement-secret'],
    'nested verified timestamp' => ['user.email_verified_at', null],
    'nested account status' => ['customer.status', CustomerAccountStatus::Pending->value],
    'nested user link' => ['customer.user_id', 999999],
    'nested customer link' => ['customer.customer_id', 999999],
    'nested approver' => ['customer.approved_by_user_id', 999999],
    'nested approval timestamp' => ['customer.approved_at', '2026-01-01 00:00:00'],
]);

it('does not allow another customer or spoofed ids to be targeted', function () {
    [$customer, $user, $account] = ($this->makeCustomer)();
    [$otherCustomer, $otherUser, $otherAccount] = ($this->makeCustomer)();

    $ownBefore = ($this->profileState)($user, $customer, $account);
    $otherBefore = ($this->profileState)($otherUser, $otherCustomer, $otherAccount);

    $payload = ($this->profilePayload)();
    $payload['user_id'] = $otherUser->id;
    $payload['customer_id'] = $otherCustomer->id;
    $payload['customer_account_id'] = $otherAccount->id;

    expect(fn () => app(UpdateCustomerProfile::class)->execute($payload, $user))
        ->toThrow(ValidationException::class);

    expect(($this->profileState)($user, $customer, $account))->toBe($ownBefore)
        ->and(($this->profileState)($otherUser, $otherCustomer, $otherAccount))->toBe($otherBefore);
});

it('denies profile updates to supervisors and agents', function (string $role) {
    $actor = User::factory()->create(['active' => true]);
    $actor->assignRole($role);

    $userCount = User::query()->count();
    $customerCount = Customer::query()->count();
    $accountCount = CustomerAccount::query()->count();

    expect(fn () => app(UpdateCustomerProfile::class)->execute(
        ($this->profilePayload)(),
        $actor
    ))->toThrow(AuthorizationException::class);

    expect(User::query()->count())->toBe($userCount)
        ->and(Customer::query()->count())->toBe($customerCount)
        ->and(CustomerAccount::query()->count())->toBe($accountCount)
        ->and($actor->fresh()->getRoleNames()->all())->toBe([$role]);
})->with(['Supervisor', 'Agent']);

it('denies profile updates to inactive users', function () {
    [$customer, $user, $account] = ($this->makeCustomer)(userActive: false);
    $before = ($this->profileState)($user, $customer, $account);

    expect(fn () => app(UpdateCustomerProfile::class)->execute(
        ($this->profilePayload)(),
        $user
    ))->toThrow(AuthorizationException::class);

    expect(($this->profileState)($user, $customer, $account))->toBe($before);
});

it('denies profile updates to pending customer accounts', function () {
    [$customer, $user, $account] = ($this->makeCustomer)(
        status: CustomerAccountStatus::Pending
    );
    $before = ($this->profileState)($user, $customer, $account);

    expect(fn () => app(UpdateCustomerProfile::class)->execute(
        ($this->profilePayload)(),
        $user
    ))->toThrow(AuthorizationException::class);

    expect(($this->profileState)($user, $customer, $account))->toBe($before);
});

it('rejects a profile email already used by another user', function () {
    [$customer, $user, $account] = ($this->makeCustomer)();

    $otherUser = User::factory()->create([
        'email' => 'taken-profile-email@example.test',
    ]);

    $before = ($this->profileState)($user, $customer, $account);
    $otherBefore = $otherUser->only(['name', 'email', 'active']);

    expect(fn () => app(UpdateCustomerProfile::class)->execute(
        ($this->profilePayload)(['email' => 'taken-profile-email@example.test']),
        $user
    ))->toThrow(ValidationException::class);

    expect(($this->profileState)($user, $customer, $account))->toBe($before)
        ->and($otherUser->fresh()->only(['name', 'email', 'active']))->toBe($otherBefore);
});

it('rejects a profile contact identity already used by another customer', function () {
    [$customer, $user, $account] = ($this->makeCustomer)();

    $otherCustomer = Customer::factory()->create([
        'contact_identity' => 'taken-contact-identity@example.test',
    ]);

    $before = ($this->profileState)($user, $customer, $account);
    $otherBefore = $otherCustomer->only(['name', 'contact_identity', 'contact_details']);

    expect(fn () => app(UpdateCustomerProfile::class)->execute(
        ($this->profilePayload)([], [
            'contact_identity' => 'taken-contact-identity@example.test',
        ]),
        $user
    ))->toThrow(ValidationException::class);

    expect(($this->profileState)($user, $customer, $account))->toBe($before)
        ->and($otherCustomer->fresh()->only(['name', 'contact_identity', 'contact_details']))->toBe($otherBefore);
});

it('requires customer contact details when updating the profile', function (mixed $contactDetails) {
    [$customer, $user, $account] = ($this->makeCustomer)();
    $before = ($this->profileState)($user, $customer, $account);

    expect(fn () => app(UpdateCustomerProfile::class)->execute(
        ($this->profilePayload)([], ['contact_details' => $contactDetails]),
        $user
    ))->toThrow(ValidationException::class);

    expect(($this->profileState)($user, $customer, $account))->toBe($before);
})->with([
    'empty array' => [[]],
    'null' => [null],
]);
