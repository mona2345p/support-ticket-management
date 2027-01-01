<?php

namespace App\Filament\Admin\Resources\UserResource\Pages;

use App\Actions\AssignApplicationRole;
use App\Filament\Admin\Resources\UserResource;
use App\Models\User;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateUser extends CreateRecord
{
    protected static string $resource = UserResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $role = $data['role'];
        $active = (bool) ($data['active'] ?? true);
        $departmentIds = $data['department_ids'] ?? [];

        unset(
            $data['role'],
            $data['active'],
            $data['department_ids'],
            $data['confirm_deactivation_without_reassignment'],
        );

        try {
            return DB::transaction(function () use ($data, $role, $active, $departmentIds): Model {
                $user = User::query()->create($data);

                $user->forceFill(['active' => $active])->save();

                app(AssignApplicationRole::class)->execute($user, $role, departmentIds: $departmentIds);

                return $user->refresh();
            });
        } catch (ValidationException $exception) {
            throw $this->mapValidationExceptionToForm($exception);
        }
    }

    private function mapValidationExceptionToForm(ValidationException $exception): ValidationException
    {
        return ValidationException::withMessages(
            collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => [
                    in_array(explode('.', $field)[0], ['role', 'department_ids'], true) ? "data.{$field}" : $field => $messages,
                ])
                ->all()
        );
    }
}
