<?php

namespace App\Filament\Admin\Resources\UserResource\Pages;

use App\Actions\AssignApplicationRole;
use App\Actions\ManageDepartmentMembership;
use App\Filament\Admin\Resources\UserResource;
use App\Models\User;
use App\Support\Access\AccessContext;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var User $record */
        $record = $this->getRecord();

        $data['role'] = $record->getRoleNames()->first();
        $data['department_ids'] = $record->departments()->pluck('departments.id')->all();

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var User $record */
        $role = $data['role'];
        $active = (bool) ($data['active'] ?? false);
        $departmentIds = $data['department_ids'] ?? [];
        $confirmed = (bool) ($data['confirm_deactivation_without_reassignment'] ?? false);

        unset(
            $data['role'],
            $data['active'],
            $data['department_ids'],
            $data['confirm_deactivation_without_reassignment'],
        );

        try {
            return DB::transaction(function () use ($record, $data, $role, $active, $confirmed, $departmentIds): Model {
                $roleAction = app(AssignApplicationRole::class);

                $roleAction->assertCanAssign($record, $role);

                if (UserResource::requiresDeactivationConfirmation($record, $active) && ! $confirmed) {
                    throw ValidationException::withMessages([
                        'data.confirm_deactivation_without_reassignment' => 'Confirm deactivation without reassignment or reassign the open tickets first.',
                    ]);
                }

                $record->fill($data);
                $record->forceFill(['active' => $active])->save();

                $roleAction->execute($record, $role);

                if ($role === AccessContext::ROLE_AGENT) {
                    app(ManageDepartmentMembership::class)->execute($record, $departmentIds);
                }

                return $record->refresh();
            });
        } catch (ValidationException $exception) {
            throw $this->mapRoleValidationException($exception);
        }
    }

    private function mapRoleValidationException(ValidationException $exception): ValidationException
    {
        $roleMessage = $exception->errors()['role'][0] ?? null;

        if ($roleMessage === null) {
            return $exception;
        }

        return ValidationException::withMessages([
            'data.role' => $roleMessage,
        ]);
    }
}
