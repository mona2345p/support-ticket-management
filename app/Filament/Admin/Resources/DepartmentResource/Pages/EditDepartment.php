<?php

namespace App\Filament\Admin\Resources\DepartmentResource\Pages;

use App\Filament\Admin\Resources\DepartmentResource;
use App\Models\Department;
use App\Models\User;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class EditDepartment extends EditRecord
{
    protected static string $resource = DepartmentResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Department $record */
        $record = $this->getRecord();

        $data['supervisor_ids'] = DepartmentResource::supervisorIds($record);

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Department $record */
        $supervisorIds = $data['supervisor_ids'] ?? [];

        unset($data['supervisor_ids']);

        $record->update($data);

        /** @var User $actor */
        $actor = Auth::user();

        DepartmentResource::syncSupervisors($record, $supervisorIds, $actor);

        return $record->refresh();
    }
}
