<?php

use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Filament\Admin\Resources\TicketResource\Pages\CreateTicket as AdminCreateTicket;
use App\Filament\Agent\Resources\TicketResource\Pages\CreateTicket as AgentCreateTicket;
use App\Filament\Supervisor\Resources\TicketResource\Pages\CreateTicket as SupervisorCreateTicket;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    foreach (['Admin', 'Supervisor', 'Agent', 'Customer'] as $roleName) {
        Role::findOrCreate($roleName, 'web');
    }

    $this->makeActor = function (string $roleName): User {
        $user = User::factory()->create(['active' => true]);
        $user->assignRole($roleName);

        return $user;
    };

    $this->makeActiveCustomer = function (): array {
        $user = User::factory()->create(['active' => true]);
        $user->assignRole('Customer');
        $approver = User::factory()->create(['active' => true]);
        $customer = Customer::factory()->create();

        CustomerAccount::factory()->active($approver)->create([
            'user_id' => $user->id,
            'customer_id' => $customer->id,
        ]);

        return [$customer, $user];
    };
});

it('shows scheduling and routing fields on admin ticket create form with allowed initial statuses', function () {
    $admin = ($this->makeActor)('Admin');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create(['name' => 'Support']);

    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(AdminCreateTicket::class)
        ->assertFormFieldExists('department_id')
        ->assertFormFieldExists('priority')
        ->assertFormFieldExists('status')
        ->assertFormFieldExists('due_date')
        ->assertFormFieldExists('status', function ($field): bool {
            return $field->getOptions() === [
                TicketStatus::New->value => TicketStatus::New->value,
                TicketStatus::InProgress->value => TicketStatus::InProgress->value,
            ];
        })
        ->assertFormFieldExists('priority', function ($field): bool {
            return $field->getOptions() === collect(TicketPriority::cases())
                ->mapWithKeys(fn (TicketPriority $priority): array => [$priority->value => $priority->value])
                ->all();
        });
});

it('restricts supervisor department options to assigned departments and exposes allowed initial statuses', function () {
    $supervisor = ($this->makeActor)('Supervisor');
    $assigned = Department::factory()->create(['name' => 'Assigned Dept']);
    $other = Department::factory()->create(['name' => 'Other Dept']);
    $supervisor->departments()->attach($assigned);

    $this->actingAs($supervisor);
    Filament::setCurrentPanel(Filament::getPanel('supervisor'));

    Livewire::test(SupervisorCreateTicket::class)
        ->assertFormFieldExists('department_id', function ($field) use ($assigned, $other): bool {
            $options = $field->getOptions();

            return array_key_exists($assigned->id, $options)
                && ! array_key_exists($other->id, $options);
        })
        ->assertFormFieldExists('priority')
        ->assertFormFieldExists('due_date')
        ->assertFormFieldExists('status', function ($field): bool {
            return $field->getOptions() === [
                TicketStatus::New->value => TicketStatus::New->value,
                TicketStatus::InProgress->value => TicketStatus::InProgress->value,
            ];
        });
});

it('validates due date on admin and supervisor ticket create forms', function (string $panel, string $page) {
    $actor = ($this->makeActor)(ucfirst($panel));
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();
    if ($panel === 'supervisor') {
        $actor->departments()->attach($department);
    }

    $this->actingAs($actor);
    Filament::setCurrentPanel(Filament::getPanel($panel));

    Livewire::test($page)
        ->fillForm([
            'title' => 'Need help',
            'description' => 'Something is broken.',
            'customer_id' => $customer->id,
            'department_id' => $department->id,
            'priority' => TicketPriority::Low->value,
            'status' => TicketStatus::New->value,
            'due_date' => now()->subDay()->toDateString(),
        ])
        ->call('create')
        ->assertHasFormErrors(['due_date']);

    expect(Ticket::withoutGlobalScopes()->count())->toBe(0);
})->with([
    'admin' => ['admin', AdminCreateTicket::class],
    'supervisor' => ['supervisor', SupervisorCreateTicket::class],
]);

it('requires an assignee only when a ticket is created as In Progress', function (string $panel, string $page) {
    Permission::findOrCreate('create-ticket', 'web');
    $actor = ($this->makeActor)(ucfirst($panel));
    $actor->givePermissionTo('create-ticket');
    [$customer] = ($this->makeActiveCustomer)();
    $department = Department::factory()->create();
    $agent = ($this->makeActor)('Agent');
    $agent->departments()->attach($department);

    if ($panel === 'supervisor') {
        $actor->departments()->attach($department);
    }

    $this->actingAs($actor);
    Filament::setCurrentPanel(Filament::getPanel($panel));

    $data = [
        'title' => 'Need help',
        'description' => 'Something is broken.',
        'customer_id' => $customer->id,
        'department_id' => $department->id,
        'priority' => TicketPriority::Low->value,
        'due_date' => now()->addDay()->toDateString(),
    ];

    Livewire::test($page)
        ->fillForm([...$data, 'status' => TicketStatus::InProgress->value])
        ->call('create')
        ->assertHasFormErrors(['assignee_user_id' => 'required']);

    expect(Ticket::withoutGlobalScopes()->count())->toBe(0);

    Livewire::test($page)
        ->fillForm([...$data, 'status' => TicketStatus::New->value])
        ->call('create')
        ->assertHasNoFormErrors();

    Livewire::test($page)
        ->fillForm([...$data, 'status' => TicketStatus::InProgress->value, 'assignee_user_id' => $agent->id])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Ticket::withoutGlobalScopes()->where('status', TicketStatus::InProgress->value)->sole()->assignee_user_id)
        ->toBe($agent->id);
})->with([
    'admin' => ['admin', AdminCreateTicket::class],
    'supervisor' => ['supervisor', SupervisorCreateTicket::class],
]);

it('offers only New on the Agent ticket create form', function () {
    $agent = ($this->makeActor)('Agent');

    $this->actingAs($agent);
    Filament::setCurrentPanel(Filament::getPanel('agent'));

    Livewire::test(AgentCreateTicket::class)
        ->assertFormFieldExists('status', fn ($field): bool => $field->getOptions() === [
            TicketStatus::New->value => TicketStatus::New->value,
        ]);
});
