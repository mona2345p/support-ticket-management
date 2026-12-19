<?php

use App\Enums\TicketStatus;
use App\Filament\Admin\Resources\UserResource\Pages\CreateUser;
use App\Filament\Admin\Resources\UserResource\Pages\EditUser;
use App\Filament\Admin\Resources\UserResource\Pages\ListUsers;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Ticket;
use App\Models\TicketActivity;
use App\Models\TicketComment;
use App\Models\User;
use Filament\Facades\Filament;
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
