<?php

use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Access\AccessContext;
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

    $this->makeCustomerUser = function (Customer $customer): User {
        $user = ($this->makeUser)('Customer');
        $approver = User::factory()->create(['active' => true]);

        CustomerAccount::factory()->active($approver)->create([
            'user_id' => $user->id,
            'customer_id' => $customer->id,
        ]);

        return $user->fresh();
    };
});

it('prevents a supervisor from accessing tickets outside their departments', function () {
    $ownDepartment = Department::factory()->create();
    $otherDepartment = Department::factory()->create();

    $supervisor = ($this->makeUser)('Supervisor');
    $supervisor->departments()->attach($ownDepartment);
    $supervisor = $supervisor->fresh();

    $ownTicket = Ticket::factory()->forDepartment($ownDepartment)->create();
    $otherTicket = Ticket::factory()->forDepartment($otherDepartment)->create();

    $this->actingAs($supervisor);

    $context = new AccessContext($supervisor);
    $visibleIds = Ticket::query()->tap(fn ($query) => $context->visibility()->constrainTickets($query))->pluck('id')->all();

    expect($visibleIds)->toContain($ownTicket->id)
        ->not->toContain($otherTicket->id)
        ->and($context->visibility()->canViewTicket($ownTicket->fresh()))->toBeTrue()
        ->and($context->visibility()->canViewTicket($otherTicket->fresh()))->toBeFalse();
});

it('prevents an agent from accessing unassigned or other-agent tickets', function () {
    $department = Department::factory()->create();
    $agent = ($this->makeUser)('Agent');
    $agent->departments()->attach($department);
    $otherAgent = ($this->makeUser)('Agent');
    $otherAgent->departments()->attach($department);

    $ownAssigned = Ticket::factory()->forDepartment($department)->assignedTo($agent)->create();
    $unassignedSameDepartment = Ticket::factory()->forDepartment($department)->unassigned()->create();
    $otherAgentAssigned = Ticket::factory()->forDepartment($department)->assignedTo($otherAgent)->create();

    $this->actingAs($agent);

    $context = new AccessContext($agent);
    $visibleIds = Ticket::query()->tap(fn ($query) => $context->visibility()->constrainTickets($query))->pluck('id')->all();

    expect($visibleIds)->toContain($ownAssigned->id)
        ->not->toContain($unassignedSameDepartment->id)
        ->not->toContain($otherAgentAssigned->id)
        ->and($context->visibility()->canViewTicket($ownAssigned->fresh()))->toBeTrue()
        ->and($context->visibility()->canViewTicket($unassignedSameDepartment->fresh()))->toBeFalse()
        ->and($context->visibility()->canViewTicket($otherAgentAssigned->fresh()))->toBeFalse();
});

it('prevents a customer from accessing another customer\'s tickets', function () {
    $customer = Customer::factory()->create();
    $otherCustomer = Customer::factory()->create();
    $customerUser = ($this->makeCustomerUser)($customer);

    $ownTicket = Ticket::factory()->forCustomer($customer)->create();
    $otherTicket = Ticket::factory()->forCustomer($otherCustomer)->create();

    $this->actingAs($customerUser);

    $context = new AccessContext($customerUser);
    $visibleIds = Ticket::query()->tap(fn ($query) => $context->visibility()->constrainTickets($query))->pluck('id')->all();

    expect($visibleIds)->toContain($ownTicket->id)
        ->not->toContain($otherTicket->id)
        ->and($context->visibility()->canViewTicket($ownTicket->fresh()))->toBeTrue()
        ->and($context->visibility()->canViewTicket($otherTicket->fresh()))->toBeFalse();
});

it('shows full customer records only when they have scoped tickets for the viewer', function () {
    $departmentA = Department::factory()->create();
    $departmentB = Department::factory()->create();

    $supervisor = ($this->makeUser)('Supervisor');
    $supervisor->departments()->attach($departmentA);

    $agent = ($this->makeUser)('Agent');
    $agent->departments()->attach($departmentA);

    $customerInScope = Customer::factory()->create(['name' => 'In Scope Customer']);
    $customerOutOfScope = Customer::factory()->create(['name' => 'Out Of Scope Customer']);

    $supervisorVisibleTicket = Ticket::factory()->forCustomer($customerInScope)->forDepartment($departmentA)->create();
    Ticket::factory()->forCustomer($customerOutOfScope)->forDepartment($departmentB)->create();

    $supervisor = $supervisor->fresh();
    $this->actingAs($supervisor);

    $supervisorContext = new AccessContext($supervisor);
    $supervisorCustomerIds = Customer::query()
        ->tap(fn ($query) => $supervisorContext->visibility()->constrainCustomers($query))
        ->pluck('id')
        ->all();

    expect($supervisorCustomerIds)->toContain($customerInScope->id)
        ->not->toContain($customerOutOfScope->id)
        ->and($supervisorContext->visibility()->canViewCustomer($customerInScope->fresh()))->toBeTrue()
        ->and($supervisorContext->visibility()->canViewCustomer($customerOutOfScope->fresh()))->toBeFalse()
        ->and($supervisorContext->visibility()->canViewTicket($supervisorVisibleTicket->fresh()))->toBeTrue();

    // Agent only sees customer when a ticket is assigned to that agent.
    $agentCustomerInScope = Customer::factory()->create(['name' => 'Agent In Scope Customer']);
    $agentCustomerOutOfScope = Customer::factory()->create(['name' => 'Agent Out Of Scope Customer']);
    Ticket::factory()->forCustomer($agentCustomerInScope)->forDepartment($departmentA)->assignedTo($agent)->create();
    Ticket::factory()->forCustomer($agentCustomerOutOfScope)->forDepartment($departmentA)->unassigned()->create();

    $this->actingAs($agent);

    $agentContext = new AccessContext($agent);
    $agentCustomerIds = Customer::query()
        ->tap(fn ($query) => $agentContext->visibility()->constrainCustomers($query))
        ->pluck('id')
        ->all();

    expect($agentCustomerIds)->toContain($agentCustomerInScope->id)
        ->not->toContain($agentCustomerOutOfScope->id)
        ->and($agentContext->visibility()->canViewCustomer($agentCustomerInScope->fresh()))->toBeTrue()
        ->and($agentContext->visibility()->canViewCustomer($agentCustomerOutOfScope->fresh()))->toBeFalse();
});
