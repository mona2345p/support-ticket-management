<?php

use App\Enums\CustomerAccountStatus;
use App\Filament\Supervisor\Resources\TicketResource as SupervisorTicketResource;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\User;
use Filament\Facades\Filament;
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

    $this->makeCustomerAccount = function (Customer $customer, CustomerAccountStatus $status): CustomerAccount {
        $approver = User::factory()->create(['active' => true]);

        return CustomerAccount::factory()->create([
            'user_id' => User::factory()->create(['active' => true])->id,
            'customer_id' => $customer->id,
            'status' => $status,
            'approved_by_user_id' => $status === CustomerAccountStatus::Pending ? null : $approver->id,
            'approved_at' => $status === CustomerAccountStatus::Pending ? null : now(),
        ]);
    };
});

it('allows a supervisor to look up an active customer with no prior tickets for first-ticket creation', function () {
    $assignedDepartment = Department::factory()->create();
    $otherDepartment = Department::factory()->create();

    $supervisor = ($this->makeUser)('Supervisor');
    $supervisor->departments()->attach($assignedDepartment);
    $supervisor = $supervisor->fresh();

    $activeCustomerNoTickets = Customer::factory()->create(['name' => 'First Ticket Customer']);
    ($this->makeCustomerAccount)($activeCustomerNoTickets, CustomerAccountStatus::Active);

    $activeCustomerWithOtherDepartmentTicket = Customer::factory()->create(['name' => 'Other Dept Customer']);
    ($this->makeCustomerAccount)($activeCustomerWithOtherDepartmentTicket, CustomerAccountStatus::Active);
    Ticket::factory()->forCustomer($activeCustomerWithOtherDepartmentTicket)->forDepartment($otherDepartment)->create();

    $pendingCustomer = Customer::factory()->create(['name' => 'Pending Customer']);
    ($this->makeCustomerAccount)($pendingCustomer, CustomerAccountStatus::Pending);

    $this->actingAs($supervisor);
    Filament::setCurrentPanel(Filament::getPanel('supervisor'));

    $options = SupervisorTicketResource::activeCustomerOptions();

    expect($options)->toHaveKey($activeCustomerNoTickets->id)
        ->and($options[$activeCustomerNoTickets->id])->toBe('First Ticket Customer')
        ->and($options)->toHaveKey($activeCustomerWithOtherDepartmentTicket->id)
        ->and($options)->not->toHaveKey($pendingCustomer->id);

    $searchResults = SupervisorTicketResource::activeCustomerOptions('First Ticket');
    expect($searchResults)->toBe([$activeCustomerNoTickets->id => 'First Ticket Customer']);

    $label = SupervisorTicketResource::activeCustomerLabel($activeCustomerNoTickets->id);
    expect($label)->toBe('First Ticket Customer');

    // Full customer record remains out of scope when there are no tickets in assigned departments.
    expect($supervisor->can('view', $activeCustomerNoTickets->fresh()))->toBeFalse();
    expect(Customer::query()->whereKey($activeCustomerNoTickets->id)->exists())->toBeFalse();
});
