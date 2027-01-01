<?php

use App\Enums\TicketStatus;
use App\Filament\Admin\Resources\UserResource\Pages\CreateUser;
use App\Filament\Admin\Resources\UserResource\Pages\EditUser;
use App\Filament\Admin\Resources\UserResource\Pages\ListUsers;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\TicketActivity;
use App\Models\TicketComment;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    foreach (['Admin', 'Supervisor', 'Agent', 'Customer'] as $roleName) {
        Role::findOrCreate($roleName, 'web');
    }

    $this->admin = User::factory()->create(['active' => true]);
    $this->admin->assignRole('Admin');

    $this->actingAs($this->admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $this->makeCustomerWithHistory = function (): array {
        $customer = Customer::factory()->create([
            'name' => 'Protected Customer',
            'contact_identity' => 'protected-customer@example.test',
            'contact_details' => ['email' => 'protected-customer@example.test'],
        ]);

        $user = User::factory()->create([
            'name' => 'Customer User',
            'email' => 'customer-user@example.test',
            'active' => true,
        ]);
        $user->assignRole('Customer');

        $approver = User::factory()->create(['active' => true]);
        $account = CustomerAccount::factory()->active($approver)->create([
            'user_id' => $user->id,
            'customer_id' => $customer->id,
        ]);

        $ticket = Ticket::factory()
            ->forCustomer($customer)
            ->createdBy($user)
            ->create(['title' => 'Existing customer ticket']);

        $comment = TicketComment::factory()->create([
            'ticket_id' => $ticket->id,
            'body' => 'Existing customer reply',
        ]);

        $activity = TicketActivity::factory()
            ->withEvent('Ticket created')
            ->create(['ticket_id' => $ticket->id]);

        return [$customer, $user, $account, $ticket, $comment, $activity];
    };
});

it('denies non-admin users access to the user resource', function () {
    $agent = User::factory()->create(['active' => true]);
    $agent->assignRole('Agent');

    $this->actingAs($agent);

    $this->get('/admin/users')->assertForbidden();
});

it('lists users for admins', function () {
    $user = User::factory()->create(['name' => 'Listed Agent']);
    $user->assignRole('Agent');

    Livewire::test(ListUsers::class)
        ->assertSuccessful()
        ->assertSee('Listed Agent');
});

it('creates a user with exactly one role and the active flag', function () {
    Livewire::test(CreateUser::class)
        ->set('data.name', 'New Agent')
        ->set('data.email', 'new-agent@example.test')
        ->set('data.password', 'password')
        ->set('data.role', 'Agent')
        ->set('data.department_ids', [Department::factory()->create()->id])
        ->set('data.active', true)
        ->call('create')
        ->assertHasNoFormErrors();

    $user = User::query()->where('email', 'new-agent@example.test')->sole();

    expect($user->active)->toBeTrue()
        ->and($user->getRoleNames()->all())->toBe(['Agent'])
        ->and(Hash::check('password', $user->password))->toBeTrue();
});

it('replaces the existing application role when editing a user', function () {
    $user = User::factory()->create(['active' => true]);
    $user->assignRole('Agent');

    Livewire::test(EditUser::class, ['record' => $user->id])
        ->set('data.role', 'Supervisor')
        ->call('save')
        ->assertHasNoFormErrors();

    $user = $user->fresh();

    expect($user->getRoleNames()->all())->toBe(['Supervisor'])
        ->and($user->roles)->toHaveCount(1);
});

it('requires explicit confirmation to deactivate a user with open assigned tickets', function () {
    $agent = User::factory()->create(['active' => true]);
    $agent->assignRole('Agent');
    $agent->departments()->attach(Department::factory()->create());

    $openTickets = collect([
        TicketStatus::New,
        TicketStatus::InProgress,
        TicketStatus::PendingResponse,
    ])->map(fn (TicketStatus $status): Ticket => Ticket::factory()
        ->assignedTo($agent)
        ->withStatus($status)
        ->create());

    Livewire::test(EditUser::class, ['record' => $agent->id])
        ->set('data.active', false)
        ->assertSee('3 open ticket(s)')
        ->call('save')
        ->assertHasFormErrors(['confirm_deactivation_without_reassignment']);

    expect($agent->fresh()->active)->toBeTrue();

    foreach ($openTickets as $ticket) {
        expect($ticket->fresh()->assignee_user_id)->toBe($agent->id);
    }

    Livewire::test(EditUser::class, ['record' => $agent->id])
        ->set('data.active', false)
        ->set('data.confirm_deactivation_without_reassignment', true)
        ->call('save')
        ->assertHasNoFormErrors();

    expect($agent->fresh()->active)->toBeFalse();

    foreach ($openTickets as $ticket) {
        expect($ticket->fresh()->assignee_user_id)->toBe($agent->id);
    }
});

it('deactivates a user without confirmation when there are no open assigned tickets', function () {
    $agent = User::factory()->create(['active' => true]);
    $agent->assignRole('Agent');
    $agent->departments()->attach(Department::factory()->create());

    Ticket::factory()
        ->assignedTo($agent)
        ->withStatus(TicketStatus::Closed)
        ->create();

    Livewire::test(EditUser::class, ['record' => $agent->id])
        ->set('data.active', false)
        ->call('save')
        ->assertHasNoFormErrors();

    expect($agent->fresh()->active)->toBeFalse();
});

it('rejects every direct customer-to-staff conversion through the user resource', function (string $staffRole) {
    [, $user] = ($this->makeCustomerWithHistory)();

    Livewire::test(EditUser::class, ['record' => $user->id])
        ->set('data.role', $staffRole)
        ->call('save')
        ->assertHasFormErrors(['role'])
        ->assertSee('Create a separate staff user account instead.');

    expect($user->fresh()->getRoleNames()->all())->toBe(['Customer']);
})->with([
    'admin' => ['Admin'],
    'supervisor' => ['Supervisor'],
    'agent' => ['Agent'],
]);

it('preserves customer data and history when a conversion is rejected', function () {
    [$customer, $user, $account, $ticket, $comment, $activity] = ($this->makeCustomerWithHistory)();

    $before = [
        'user' => $user->fresh()->getAttributes(),
        'roles' => $user->fresh()->getRoleNames()->all(),
        'account' => $account->fresh()->getAttributes(),
        'customer' => $customer->fresh()->getAttributes(),
        'ticket' => $ticket->fresh()->getAttributes(),
        'comment' => $comment->fresh()->getAttributes(),
        'activity' => $activity->fresh()->getAttributes(),
    ];

    Livewire::test(EditUser::class, ['record' => $user->id])
        ->set('data.name', 'Changed Customer Name')
        ->set('data.email', 'changed-customer@example.test')
        ->set('data.password', 'changed-password')
        ->set('data.active', false)
        ->set('data.role', 'Agent')
        ->call('save')
        ->assertHasFormErrors(['role']);

    expect($user->fresh()->getAttributes())->toBe($before['user'])
        ->and($user->fresh()->getRoleNames()->all())->toBe($before['roles'])
        ->and($account->fresh()->getAttributes())->toBe($before['account'])
        ->and($customer->fresh()->getAttributes())->toBe($before['customer'])
        ->and($ticket->fresh()->getAttributes())->toBe($before['ticket'])
        ->and($comment->fresh()->getAttributes())->toBe($before['comment'])
        ->and($activity->fresh()->getAttributes())->toBe($before['activity'])
        ->and($customer->fresh()->tickets()->count())->toBe(1)
        ->and($ticket->fresh()->ticketComments()->count())->toBe(1)
        ->and($ticket->fresh()->ticketActivities()->count())->toBe(1);
});

it('creates a separate staff user without modifying existing customer records', function () {
    [$customer, $customerUser, $account, $ticket, $comment, $activity] = ($this->makeCustomerWithHistory)();

    $before = [
        'user' => $customerUser->fresh()->getAttributes(),
        'roles' => $customerUser->fresh()->getRoleNames()->all(),
        'account' => $account->fresh()->getAttributes(),
        'customer' => $customer->fresh()->getAttributes(),
        'ticket' => $ticket->fresh()->getAttributes(),
        'comment' => $comment->fresh()->getAttributes(),
        'activity' => $activity->fresh()->getAttributes(),
    ];

    Livewire::test(CreateUser::class)
        ->set('data.name', 'Separate Staff User')
        ->set('data.email', 'separate-staff@example.test')
        ->set('data.password', 'password')
        ->set('data.role', 'Agent')
        ->set('data.department_ids', [Department::factory()->create()->id])
        ->set('data.active', true)
        ->call('create')
        ->assertHasNoFormErrors();

    $staff = User::query()->where('email', 'separate-staff@example.test')->sole();

    expect($staff->getRoleNames()->all())->toBe(['Agent'])
        ->and($staff->active)->toBeTrue()
        ->and($staff->customerAccount()->exists())->toBeFalse()
        ->and($customerUser->fresh()->getAttributes())->toBe($before['user'])
        ->and($customerUser->fresh()->getRoleNames()->all())->toBe($before['roles'])
        ->and($account->fresh()->getAttributes())->toBe($before['account'])
        ->and($customer->fresh()->getAttributes())->toBe($before['customer'])
        ->and($ticket->fresh()->getAttributes())->toBe($before['ticket'])
        ->and($comment->fresh()->getAttributes())->toBe($before['comment'])
        ->and($activity->fresh()->getAttributes())->toBe($before['activity']);
});

it('creates an Agent in several departments', function () {
    $departments = Department::factory()->count(2)->create();
    Department::factory()->create();

    Livewire::test(CreateUser::class)
        ->set('data.name', 'New Agent')
        ->set('data.email', 'new-agent@example.test')
        ->set('data.password', 'password')
        ->set('data.role', 'Agent')
        ->set('data.department_ids', $departments->modelKeys())
        ->call('create')
        ->assertHasNoFormErrors();

    $agent = User::query()->where('email', 'new-agent@example.test')->sole();

    expect($agent->departments()->pluck('departments.id')->all())->toEqualCanonicalizing($departments->modelKeys());
});

it('loads and changes the departments of an existing Agent', function () {
    [$kept, $removed, $added] = Department::factory()->count(3)->create();
    $agent = User::factory()->create(['active' => true]);
    $agent->assignRole('Agent');
    $agent->departments()->attach([$kept->id, $removed->id]);

    $component = Livewire::test(EditUser::class, ['record' => $agent->id]);

    expect($component->get('data.department_ids'))->toEqualCanonicalizing([$kept->id, $removed->id]);

    $component
        ->set('data.department_ids', [$kept->id, $added->id])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($agent->departments()->pluck('departments.id')->all())->toEqualCanonicalizing([$kept->id, $added->id]);
});

it('rejects creating an Agent without an existing department', function (array $departmentIds, string $errorKey) {
    Livewire::test(CreateUser::class)
        ->set('data.name', 'New Agent')
        ->set('data.email', 'new-agent@example.test')
        ->set('data.password', 'password')
        ->set('data.role', 'Agent')
        ->set('data.department_ids', $departmentIds)
        ->call('create')
        ->assertHasFormErrors([$errorKey]);

    expect(User::query()->where('email', 'new-agent@example.test')->exists())->toBeFalse();
})->with([
    'none selected' => [[], 'department_ids'],
    'nonexistent' => [[999999], 'department_ids.0'],
]);

it('requires a department before saving an Agent who has none', function () {
    $department = Department::factory()->create();
    $agent = User::factory()->create(['name' => 'Original Name', 'active' => true]);
    $agent->assignRole('Agent');

    $component = Livewire::test(EditUser::class, ['record' => $agent->id])
        ->set('data.name', 'Changed Name')
        ->call('save')
        ->assertHasFormErrors(['department_ids' => 'required']);

    expect($agent->fresh()->name)->toBe('Original Name');

    $component
        ->set('data.department_ids', [$department->id])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($agent->fresh()->name)->toBe('Changed Name')
        ->and($agent->departments()->pluck('departments.id')->all())->toBe([$department->id]);
});

it('requires a department when changing another staff role to Agent', function (string $roleName) {
    $department = Department::factory()->create();
    $user = User::factory()->create(['active' => true]);
    $user->assignRole($roleName);

    $component = Livewire::test(EditUser::class, ['record' => $user->id])
        ->set('data.role', 'Agent')
        ->call('save')
        ->assertHasFormErrors(['department_ids' => 'required']);

    expect($user->fresh()->getRoleNames()->all())->toBe([$roleName]);

    $component
        ->set('data.department_ids', [$department->id])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($user->fresh()->getRoleNames()->all())->toBe(['Agent'])
        ->and($user->departments()->pluck('departments.id')->all())->toBe([$department->id]);
})->with(['Supervisor', 'Admin']);

it('shows the departments field only for the Agent role', function () {
    $component = Livewire::test(CreateUser::class)
        ->set('data.role', 'Agent')
        ->assertFormFieldVisible('department_ids');

    foreach (['Admin', 'Supervisor', 'Customer'] as $roleName) {
        $component->set('data.role', $roleName)
            ->assertFormFieldHidden('department_ids');
    }
});

it('leaves Supervisor departments unchanged when editing the user', function () {
    $department = Department::factory()->create();
    $supervisor = User::factory()->create(['active' => true]);
    $supervisor->assignRole('Supervisor');
    $supervisor->departments()->attach($department);

    Livewire::test(EditUser::class, ['record' => $supervisor->id])
        ->set('data.name', 'Renamed Supervisor')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($supervisor->fresh()->name)->toBe('Renamed Supervisor')
        ->and($supervisor->departments()->pluck('departments.id')->all())->toBe([$department->id]);
});

it('clears the departments of an Agent when the role is changed on the edit page', function (string $newRole) {
    $agent = User::factory()->create(['active' => true]);
    $agent->assignRole('Agent');
    $agent->departments()->attach(Department::factory()->count(2)->create()->modelKeys());

    Livewire::test(EditUser::class, ['record' => $agent->id])
        ->set('data.role', $newRole)
        ->call('save')
        ->assertHasNoFormErrors();

    expect($agent->fresh()->getRoleNames()->all())->toBe([$newRole])
        ->and($agent->departments()->count())->toBe(0);
})->with(['Supervisor', 'Admin']);

it('shows a role error when an Agent with an open ticket changes role and saves nothing', function (string $newRole) {
    $department = Department::factory()->create();
    $agent = User::factory()->create(['name' => 'Original Name', 'active' => true]);
    $agent->assignRole('Agent');
    $agent->departments()->attach($department);

    if ($newRole === 'Customer') {
        CustomerAccount::factory()->active($this->admin)->create(['user_id' => $agent->id]);
    }

    $ticket = Ticket::factory()->forDepartment($department)->assignedTo($agent)->create();
    $ticketBefore = $ticket->fresh()->getAttributes();

    Livewire::test(EditUser::class, ['record' => $agent->id])
        ->set('data.name', 'Changed Name')
        ->set('data.role', $newRole)
        ->call('save')
        ->assertHasFormErrors(['role']);

    expect($agent->fresh()->name)->toBe('Original Name')
        ->and($agent->fresh()->getRoleNames()->all())->toBe(['Agent'])
        ->and($agent->departments()->pluck('departments.id')->all())->toBe([$department->id])
        ->and($ticket->fresh()->getAttributes())->toBe($ticketBefore);
})->with(['Supervisor', 'Admin', 'Customer']);

it('shows a departments error when removing a department with open tickets of the Agent and saves nothing', function () {
    [$kept, $removed] = Department::factory()->count(2)->create();
    $agent = User::factory()->create(['name' => 'Original Name', 'active' => true]);
    $agent->assignRole('Agent');
    $agent->departments()->attach([$kept->id, $removed->id]);
    $ticket = Ticket::factory()->forDepartment($removed)->assignedTo($agent)->create();
    $ticketBefore = $ticket->fresh()->getAttributes();

    Livewire::test(EditUser::class, ['record' => $agent->id])
        ->set('data.name', 'Changed Name')
        ->set('data.department_ids', [$kept->id])
        ->call('save')
        ->assertHasFormErrors(['department_ids']);

    expect($agent->fresh()->name)->toBe('Original Name')
        ->and($agent->departments()->pluck('departments.id')->all())->toEqualCanonicalizing([$kept->id, $removed->id])
        ->and($ticket->fresh()->getAttributes())->toBe($ticketBefore);
});

it('shows a departments error when every department of an Agent is removed', function () {
    $department = Department::factory()->create();
    $agent = User::factory()->create(['active' => true]);
    $agent->assignRole('Agent');
    $agent->departments()->attach($department);

    Livewire::test(EditUser::class, ['record' => $agent->id])
        ->set('data.department_ids', [])
        ->call('save')
        ->assertHasFormErrors(['department_ids' => 'required']);

    expect($agent->departments()->pluck('departments.id')->all())->toBe([$department->id]);
});

it('shows a role error when creating a Customer on the users page and saves nothing', function () {
    Livewire::test(CreateUser::class)
        ->set('data.name', 'New Customer')
        ->set('data.email', 'new-customer@example.test')
        ->set('data.password', 'password')
        ->set('data.role', 'Customer')
        ->call('create')
        ->assertHasFormErrors(['role']);

    expect(User::query()->where('email', 'new-customer@example.test')->exists())->toBeFalse();
});

it('shows a departments error raised while creating an Agent and saves nothing', function () {
    $department = Department::factory()->create();

    // The department disappears after the form is validated.
    User::created(fn () => Department::query()->whereKey($department->id)->delete());

    Livewire::test(CreateUser::class)
        ->set('data.name', 'New Agent')
        ->set('data.email', 'new-agent@example.test')
        ->set('data.password', 'password')
        ->set('data.role', 'Agent')
        ->set('data.department_ids', [$department->id])
        ->call('create')
        ->assertHasFormErrors(['department_ids.0']);

    expect(User::query()->where('email', 'new-agent@example.test')->exists())->toBeFalse();
});

it('keeps a Customer with no account editable on the users page', function () {
    $user = User::factory()->create(['name' => 'Original Name', 'active' => true]);
    $user->assignRole('Customer');

    Livewire::test(EditUser::class, ['record' => $user->id])
        ->set('data.name', 'Changed Name')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($user->fresh()->name)->toBe('Changed Name')
        ->and($user->fresh()->getRoleNames()->all())->toBe(['Customer']);
});

it('shows a departments error when a selected department disappears while saving an Agent', function () {
    [$kept, $removed] = Department::factory()->count(2)->create();
    $agent = User::factory()->create(['name' => 'Original Name', 'active' => true]);
    $agent->assignRole('Agent');
    $agent->departments()->attach($kept);

    // The role is saved after the form is validated and before the departments are.
    DB::listen(function (QueryExecuted $query) use ($removed): void {
        if (str_starts_with($query->sql, 'delete from "model_has_roles"')) {
            Department::query()->whereKey($removed->id)->delete();
        }
    });

    Livewire::test(EditUser::class, ['record' => $agent->id])
        ->set('data.name', 'Changed Name')
        ->set('data.department_ids', [$kept->id, $removed->id])
        ->call('save')
        ->assertHasFormErrors(['department_ids.1'])
        ->assertSee('The selected department_ids.1 is invalid.');

    expect($agent->fresh()->name)->toBe('Original Name')
        ->and($agent->departments()->pluck('departments.id')->all())->toBe([$kept->id]);
});

it('still lets an Admin deactivate their own account', function () {
    Livewire::test(EditUser::class, ['record' => $this->admin->id])
        ->set('data.active', false)
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->admin->fresh()->active)->toBeFalse()
        ->and($this->admin->fresh()->getRoleNames()->all())->toBe(['Admin']);
});
