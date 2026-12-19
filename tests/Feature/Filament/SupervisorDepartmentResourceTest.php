<?php

use App\Filament\Supervisor\Resources\DepartmentResource as SupervisorDepartmentResource;
use App\Filament\Supervisor\Resources\DepartmentResource\Pages\ListDepartments;
use App\Models\Department;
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

    $this->makeUser = function (string $roleName): User {
        $user = User::factory()->create(['active' => true]);
        $user->assignRole($roleName);

        return $user;
    };
});

it('shows only departments assigned to the authenticated supervisor', function () {
    $assigned = Department::factory()->named('Assigned Department')->create();
    $unassigned = Department::factory()->named('Unassigned Department')->create();

    $supervisor = ($this->makeUser)('Supervisor');
    $supervisor->departments()->attach($assigned);

    $this->actingAs($supervisor);
    Filament::setCurrentPanel(Filament::getPanel('supervisor'));

    Livewire::test(ListDepartments::class)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$assigned])
        ->assertSee('Assigned Department');
});

it('excludes departments not assigned to the authenticated supervisor', function () {
    $assigned = Department::factory()->named('Assigned Department')->create();
    $unassigned = Department::factory()->named('Unassigned Department')->create();

    $supervisor = ($this->makeUser)('Supervisor');
    $supervisor->departments()->attach($assigned);

    $this->actingAs($supervisor);
    Filament::setCurrentPanel(Filament::getPanel('supervisor'));

    Livewire::test(ListDepartments::class)
        ->assertCanNotSeeTableRecords([$unassigned])
        ->assertDontSee('Unassigned Department');
});

it('scopes the resource query on the server side', function () {
    $assigned = Department::factory()->create();
    $alsoAssigned = Department::factory()->create();
    $unassigned = Department::factory()->create();

    $supervisor = ($this->makeUser)('Supervisor');
    $supervisor->departments()->attach([$assigned->id, $alsoAssigned->id]);

    $this->actingAs($supervisor);
    Filament::setCurrentPanel(Filament::getPanel('supervisor'));

    $visibleIds = SupervisorDepartmentResource::getEloquentQuery()
        ->pluck('departments.id')
        ->all();

    expect($visibleIds)->toEqualCanonicalizing([$assigned->id, $alsoAssigned->id])
        ->not->toContain($unassigned->id);
});

it('denies every department management action', function () {
    $department = Department::factory()->create();

    $supervisor = ($this->makeUser)('Supervisor');
    $supervisor->departments()->attach($department);

    $this->actingAs($supervisor);
    Filament::setCurrentPanel(Filament::getPanel('supervisor'));

    expect(SupervisorDepartmentResource::canCreate())->toBeFalse()
        ->and(SupervisorDepartmentResource::canEdit($department))->toBeFalse()
        ->and(SupervisorDepartmentResource::canDelete($department))->toBeFalse()
        ->and($supervisor->can('create', Department::class))->toBeFalse()
        ->and($supervisor->can('update', $department))->toBeFalse()
        ->and($supervisor->can('delete', $department))->toBeFalse();

    Livewire::test(ListDepartments::class)
        ->assertActionDoesNotExist('create')
        ->assertTableActionDoesNotExist('edit')
        ->assertTableActionDoesNotExist('delete')
        ->assertTableBulkActionDoesNotExist('delete')
        ->assertTableHeaderActionsExistInOrder([])
        ->assertTableRecordActionsExistInOrder([]);

    $this->get('/supervisor/departments/create')->assertNotFound();
    $this->get('/supervisor/departments/'.$department->id.'/edit')->assertNotFound();
});
