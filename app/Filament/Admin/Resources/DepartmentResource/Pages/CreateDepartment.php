<?php

namespace App\Filament\Admin\Resources\DepartmentResource\Pages;

use App\Filament\Admin\Resources\DepartmentResource;
use App\Models\Department;
use App\Models\User;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class CreateDepartment extends CreateRecord
{
    protected static string $resource = DepartmentResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $supervisorIds = $data['supervisor_ids'] ?? [];

        unset($data['supervisor_ids']);

        $department = Department::query()->create($data);

        /** @var User $actor */
        $actor = Auth::user();

        DepartmentResource::syncSupervisors($department, $supervisorIds, $actor);

        return $department->refresh();
    }
}
