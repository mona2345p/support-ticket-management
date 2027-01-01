<?php

use App\Filament\Admin\Resources\DepartmentResource\Pages\CreateDepartment;
use App\Filament\Admin\Resources\DepartmentResource\Pages\EditDepartment;
use App\Filament\Admin\Resources\DepartmentResource\Pages\ListDepartments;
use App\Models\Department;
use App\Models\Ticket;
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

    $this->admin = User::factory()->create(['active' => true]);
    $this->admin->assignRole('Admin');

    $this->makeUser = function (string $roleName, string $name): User {
        $user = User::factory()->create(['name' => $name, 'active' => true]);
        $user->assignRole($roleName);

        return $user;
    };

    $this->actingAs($this->admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('denies non-admin users access to the department resource', function () {
    $supervisor = ($this->makeUser)('Supervisor', 'Supervisor User');

    $this->actingAs($supervisor);

    $this->get('/admin/departments')->assertForbidden();
});

it('lists departments with their supervisors', function () {
    $department = Department::factory()->named('Billing')->create();
    $supervisor = ($this->makeUser)('Supervisor', 'Billing Supervisor');
    $agent = ($this->makeUser)('Agent', 'Billing Agent');

    $supervisor->departments()->attach($department);
    $agent->departments()->attach($department);

    Livewire::test(ListDepartments::class)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$department])
        ->assertSee('Billing')
        ->assertSee('Billing Supervisor')
        ->assertDontSee('Billing Agent');
});

it('creates a department and assigns only its selected supervisors', function () {
    $supervisor = ($this->makeUser)('Supervisor', 'New Supervisor');
    $agent = ($this->makeUser)('Agent', 'Unassigned Agent');

    Livewire::test(CreateDepartment::class)
        ->set('data.name', 'Billing')
        ->set('data.supervisor_ids', [$supervisor->id])
        ->call('create')
        ->assertHasNoFormErrors();

    $department = Department::query()->where('name', 'Billing')->sole();

    expect($supervisor->fresh()->departments()->whereKey($department->id)->exists())->toBeTrue()
        ->and($agent->fresh()->departments()->count())->toBe(0);
});

it('creates a department without supervisors', function () {
    Livewire::test(CreateDepartment::class)
        ->set('data.name', 'Unassigned Department')
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Department::query()->where('name', 'Unassigned Department')->exists())->toBeTrue();
});

it('rejects duplicate department names', function () {
    Department::factory()->named('Billing')->create();

    Livewire::test(CreateDepartment::class)
        ->set('data.name', 'Billing')
        ->call('create')
        ->assertHasFormErrors(['name']);
});

it('reassigns supervisors without changing agent memberships', function () {
    $department = Department::factory()->named('Billing')->create();
    $otherDepartment = Department::factory()->named('Sales')->create();
    $previousSupervisor = ($this->makeUser)('Supervisor', 'Previous Supervisor');
    $newSupervisor = ($this->makeUser)('Supervisor', 'New Supervisor');
    $agent = ($this->makeUser)('Agent', 'Existing Agent');

    $previousSupervisor->departments()->attach([$department->id, $otherDepartment->id]);
    $agent->departments()->attach($department);

    Livewire::test(EditDepartment::class, ['record' => $department->id])
        ->set('data.name', 'Updated Billing')
        ->set('data.supervisor_ids', [$newSupervisor->id])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($department->fresh()->name)->toBe('Updated Billing')
        ->and($previousSupervisor->fresh()->departments()->whereKey($department->id)->exists())->toBeFalse()
        ->and($previousSupervisor->fresh()->departments()->whereKey($otherDepartment->id)->exists())->toBeTrue()
        ->and($newSupervisor->fresh()->departments()->whereKey($department->id)->exists())->toBeTrue()
        ->and($agent->fresh()->departments()->whereKey($department->id)->exists())->toBeTrue()
        ->and($agent->fresh()->getRoleNames()->all())->toBe(['Agent']);
});

it('rejects assigning a non-supervisor to a department', function () {
    $department = Department::factory()->create();
    $agent = ($this->makeUser)('Agent', 'Invalid Assignee');

    Livewire::test(EditDepartment::class, ['record' => $department->id])
        ->set('data.supervisor_ids', [$agent->id])
        ->call('save')
        ->assertHasFormErrors(['supervisor_ids.0']);

    expect($agent->fresh()->departments()->count())->toBe(0);
});

it('deletes a department without tickets', function () {
    $department = Department::factory()->create();

    Livewire::test(ListDepartments::class)
        ->callTableAction('delete', $department);

    expect(Department::query()->whereKey($department->id)->exists())->toBeFalse();
});

it('prevents deleting a department that has tickets', function () {
    $department = Department::factory()->create();

    Ticket::factory()->forDepartment($department)->create();

    Livewire::test(ListDepartments::class)
        ->callTableAction('delete', $department)
        ->assertNotified('Department has tickets');

    expect(Department::query()->whereKey($department->id)->exists())->toBeTrue();
});

it('prevents deleting the only department of an Agent', function () {
    $department = Department::factory()->create();
    $agent = ($this->makeUser)('Agent', 'Only Here');
    $agent->departments()->attach($department);

    Livewire::test(ListDepartments::class)
        ->callTableAction('delete', $department)
        ->assertNotified("Department is an Agent's only department");

    expect(Department::query()->whereKey($department->id)->exists())->toBeTrue()
        ->and($agent->departments()->pluck('departments.id')->all())->toBe([$department->id]);
});
