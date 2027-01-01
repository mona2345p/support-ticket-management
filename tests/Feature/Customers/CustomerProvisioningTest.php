<?php

use App\Actions\CreateCustomerAccount;
use App\Actions\CreateTicket;
use App\Actions\MaintainCustomer;
use App\Enums\CustomerAccountStatus;
use App\Enums\TicketStatus;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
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

    $this->makeActor = function (string $role, bool $active = true): User {
        $user = User::factory()->create(['active' => $active]);
        $user->assignRole($role);

        return $user;
    };

    $this->makeExistingCustomer = function (): array {
        $customer = Customer::factory()->create();
        $user = User::factory()->create(['active' => true]);
        $user->assignRole('Customer');
        $approver = User::factory()->create(['active' => true]);
        $approver->assignRole('Admin');

        $account = CustomerAccount::factory()->active($approver)->create([
            'user_id' => $user->id,
            'customer_id' => $customer->id,
        ]);

        return [$customer, $user, $account, $approver];
    };

    $this->provisionCustomer = function (
        User $actor,
        CustomerAccountStatus $status,
        array $overrides = []
    ): array {
        $email = $overrides['email'] ?? fake()->unique()->safeEmail();
        $contactIdentity = $overrides['contact_identity'] ?? $email;

        $payload = array_merge([
            'name' => 'Provisioned Customer',
            'email' => $email,
            'password' => 'correct-horse-battery-staple',
            'contact_identity' => $contactIdentity,
            'contact_details' => [
                'email' => $email,
                'phone' => '+1-555-0100',
            ],
            'status' => $status->value,
        ], $overrides);

        app(CreateCustomerAccount::class)->execute($payload, $actor);

        $user = User::query()->where('email', $payload['email'])->sole();
        $customer = Customer::withoutGlobalScopes()
            ->where('contact_identity', $payload['contact_identity'])
            ->sole();
        $account = CustomerAccount::query()
            ->where('user_id', $user->id)
            ->sole();

        return [$customer, $user, $account];
    };

    $this->ticketData = function (Customer $customer): array {
        return [
            'title' => 'Provisioned customer ticket',
            'description' => 'A ticket submitted by the provisioned customer.',
            'customer_id' => $customer->id,
            'department_id' => Department::factory()->create()->id,
            'priority' => 'Medium',
            'due_date' => now()->addDays(3)->toDateString(),
        ];
    };
});

it('allows Admin to provision an Active customer with immediate panel and ticket access', function () {
    $admin = ($this->makeActor)('Admin');

    [$customer, $user, $account] = ($this->provisionCustomer)(
        $admin,
        CustomerAccountStatus::Active
    );

    expect(Customer::withoutGlobalScopes()->count())->toBe(1)
        ->and(CustomerAccount::query()->count())->toBe(1)
        ->and(User::role('Customer')->count())->toBe(1)
        ->and($user->getRoleNames()->all())->toBe(['Customer'])
        ->and($user->active)->toBeTrue()
        ->and($account->user_id)->toBe($user->id)
        ->and($account->customer_id)->toBe($customer->id)
        ->and($account->status)->toBe(CustomerAccountStatus::Active)
        ->and($account->approved_by_user_id)->toBe($admin->id)
        ->and($account->approved_at)->not->toBeNull();

    $this->actingAs($user);

    $this->get('/customer')->assertOk();

    $ticket = app(CreateTicket::class)->execute(
        ($this->ticketData)($customer),
        $user
    );

    expect($ticket->status)->toBe(TicketStatus::New)
        ->and($ticket->customer_id)->toBe($customer->id)
        ->and($ticket->created_by_user_id)->toBe($user->id);
});

it('allows Admin to provision a Pending customer who is denied access and ticket submission', function () {
    $admin = ($this->makeActor)('Admin');

    [$customer, $user, $account] = ($this->provisionCustomer)(
        $admin,
        CustomerAccountStatus::Pending
    );

    expect($account->status)->toBe(CustomerAccountStatus::Pending)
        ->and($account->approved_by_user_id)->toBeNull()
        ->and($account->approved_at)->toBeNull();

    $this->actingAs($user);

    $this->get('/customer')->assertForbidden();

    expect(fn () => app(CreateTicket::class)->execute(
        ($this->ticketData)($customer),
        $user
    ))->toThrow(AuthorizationException::class);
});

it('denies customer provisioning to non-admin and inactive admin actors', function (string $role, bool $active) {
    $actor = ($this->makeActor)($role, $active);
    $customerRoleCount = User::role('Customer')->count();

    expect(fn () => ($this->provisionCustomer)(
        $actor,
        CustomerAccountStatus::Active
    ))->toThrow(AuthorizationException::class);

    expect(Customer::withoutGlobalScopes()->count())->toBe(0)
        ->and(CustomerAccount::query()->count())->toBe(0)
        ->and(User::role('Customer')->count())->toBe($customerRoleCount);
})->with([
    'supervisor' => ['Supervisor', true],
    'agent' => ['Agent', true],
    'customer' => ['Customer', true],
    'inactive admin' => ['Admin', false],
]);

it('denies customer maintenance to non-admin and inactive admin actors', function (string $role, bool $active) {
    [$customer, $user, $account] = ($this->makeExistingCustomer)();
    $actor = ($this->makeActor)($role, $active);

    $original = $customer->only(['name', 'contact_identity', 'contact_details']);

    expect(fn () => app(MaintainCustomer::class)->execute($customer, [
        'name' => 'Unauthorized Change',
        'status' => CustomerAccountStatus::Active->value,
    ], $actor))->toThrow(AuthorizationException::class);

    expect($customer->fresh()->only(['name', 'contact_identity', 'contact_details']))->toBe($original)
        ->and(CustomerAccount::query()->count())->toBe(1)
        ->and($account->fresh()->user_id)->toBe($user->id)
        ->and($user->fresh()->getRoleNames()->all())->toBe(['Customer']);
})->with([
    'supervisor' => ['Supervisor', true],
    'agent' => ['Agent', true],
    'customer' => ['Customer', true],
    'inactive admin' => ['Admin', false],
]);

it('enforces one-to-one user and customer links on customer accounts', function () {
    [$customer, $user] = ($this->makeExistingCustomer)();
    $otherCustomer = Customer::factory()->create();
    $otherUser = User::factory()->create(['active' => true]);
    $otherUser->assignRole('Customer');

    expect(fn () => CustomerAccount::factory()->create([
        'user_id' => $user->id,
        'customer_id' => $otherCustomer->id,
    ]))->toThrow(QueryException::class);

    expect(fn () => CustomerAccount::factory()->create([
        'user_id' => $otherUser->id,
        'customer_id' => $customer->id,
    ]))->toThrow(QueryException::class);

    expect(CustomerAccount::query()->count())->toBe(1);
});

it('does not link a customer account to a non-customer user', function () {
    $admin = ($this->makeActor)('Admin');
    $agent = ($this->makeActor)('Agent');
    $customer = Customer::factory()->create();
    $email = 'non-customer-link@example.test';

    try {
        app(CreateCustomerAccount::class)->execute([
            'name' => 'Non Customer Link',
            'email' => $email,
            'password' => 'correct-horse-battery-staple',
            'contact_identity' => $email,
            'contact_details' => ['email' => $email],
            'status' => CustomerAccountStatus::Active->value,
            'user_id' => $agent->id,
            'customer_id' => $customer->id,
        ], $admin);
    } catch (ValidationException|AuthorizationException) {
    }

    expect(CustomerAccount::query()->where('user_id', $agent->id)->exists())->toBeFalse()
        ->and($agent->fresh()->customerAccount)->toBeNull()
        ->and($customer->fresh()->customerAccount?->user_id)->not->toBe($agent->id);
});

it('requires a unique contact identity when provisioning customers', function () {
    $admin = ($this->makeActor)('Admin');
    $contactIdentity = 'duplicate-contact@example.test';

    ($this->provisionCustomer)($admin, CustomerAccountStatus::Pending, [
        'email' => 'first-contact@example.test',
        'contact_identity' => $contactIdentity,
    ]);

    expect(fn () => ($this->provisionCustomer)(
        $admin,
        CustomerAccountStatus::Pending,
        [
            'email' => 'second-contact@example.test',
            'contact_identity' => $contactIdentity,
        ]
    ))->toThrow(ValidationException::class);

    expect(Customer::withoutGlobalScopes()->where('contact_identity', $contactIdentity)->count())->toBe(1)
        ->and(User::query()->where('email', 'second-contact@example.test')->exists())->toBeFalse();
});

it('requires customer contact details during provisioning', function () {
    $admin = ($this->makeActor)('Admin');
    $email = 'missing-contact-details@example.test';

    expect(fn () => app(CreateCustomerAccount::class)->execute([
        'name' => 'Missing Contact Details',
        'email' => $email,
        'password' => 'correct-horse-battery-staple',
        'contact_identity' => $email,
        'status' => CustomerAccountStatus::Pending->value,
    ], $admin))->toThrow(ValidationException::class);

    expect(Customer::query()->count())->toBe(0)
        ->and(User::query()->where('email', $email)->exists())->toBeFalse();
});

it('rejects invalid customer account statuses during provisioning', function (string $status) {
    $admin = ($this->makeActor)('Admin');
    $email = 'invalid-status-'.strtolower($status).'@example.test';

    expect(fn () => app(CreateCustomerAccount::class)->execute([
        'name' => 'Invalid Status Customer',
        'email' => $email,
        'password' => 'correct-horse-battery-staple',
        'contact_identity' => $email,
        'contact_details' => ['email' => $email],
        'status' => $status,
    ], $admin))->toThrow(ValidationException::class);

    expect(Customer::query()->count())->toBe(0)
        ->and(User::query()->where('email', $email)->exists())->toBeFalse();
})->with(['Suspended', 'Approved']);

it('does not assign a staff role during Admin provisioning', function (string $staffRole) {
    $admin = ($this->makeActor)('Admin');
    $email = strtolower($staffRole).'-provisioned@example.test';

    try {
        ($this->provisionCustomer)($admin, CustomerAccountStatus::Active, [
            'email' => $email,
            'contact_identity' => $email,
            'role' => $staffRole,
        ]);
    } catch (ValidationException) {
        expect(User::query()->where('email', $email)->exists())->toBeFalse();

        return;
    }

    $user = User::query()->where('email', $email)->sole();

    expect($user->getRoleNames()->all())->toBe(['Customer'])
        ->and($user->hasAnyRole(['Admin', 'Supervisor', 'Agent']))->toBeFalse();
})->with([['Admin'], ['Supervisor'], ['Agent']]);

it('maintains existing customer links and records', function () {
    $admin = ($this->makeActor)('Admin');
    [$customer, $user, $account] = ($this->makeExistingCustomer)();

    $ticket = Ticket::factory()
        ->forCustomer($customer)
        ->createdBy($user)
        ->create();

    $userId = $user->id;
    $accountId = $account->id;
    $ticketId = $ticket->id;

    app(MaintainCustomer::class)->execute($customer, [
        'name' => 'Updated Customer',
        'contact_identity' => 'updated-customer@example.test',
        'contact_details' => [
            'email' => 'updated-customer@example.test',
            'phone' => '+1-555-0199',
        ],
        'status' => CustomerAccountStatus::Active->value,
    ], $admin);

    $customer = $customer->fresh();

    expect($customer->name)->toBe('Updated Customer')
        ->and($customer->contact_identity)->toBe('updated-customer@example.test')
        ->and(Customer::withoutGlobalScopes()->count())->toBe(1)
        ->and(CustomerAccount::query()->count())->toBe(1)
        ->and($account->fresh()->getKey())->toBe($accountId)
        ->and($account->fresh()->user_id)->toBe($userId)
        ->and($account->fresh()->customer_id)->toBe($customer->id)
        ->and($account->fresh()->status)->toBe(CustomerAccountStatus::Active)
        ->and($user->fresh()->getKey())->toBe($userId)
        ->and($user->fresh()->getRoleNames()->all())->toBe(['Customer'])
        ->and($ticket->fresh()->getKey())->toBe($ticketId)
        ->and($ticket->fresh()->customer_id)->toBe($customer->id);
});

it('saves nothing when the customer role cannot be assigned during provisioning', function (CustomerAccountStatus $status) {
    $admin = ($this->makeActor)('Admin');
    Role::findByName('Customer')->delete();

    expect(fn () => ($this->provisionCustomer)($admin, $status))
        ->toThrow(RoleDoesNotExist::class);

    expect(User::query()->pluck('id')->all())->toBe([$admin->id])
        ->and(Customer::withoutGlobalScopes()->count())->toBe(0)
        ->and(CustomerAccount::query()->count())->toBe(0);
})->with([
    'pending' => [CustomerAccountStatus::Pending],
    'active' => [CustomerAccountStatus::Active],
]);
