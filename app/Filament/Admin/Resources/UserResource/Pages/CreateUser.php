<?php

namespace App\Filament\Admin\Resources\UserResource\Pages;

use App\Actions\AssignApplicationRole;
use App\Actions\ManageDepartmentMembership;
use App\Filament\Admin\Resources\UserResource;
use App\Models\User;
use App\Support\Access\AccessContext;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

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

        return DB::transaction(function () use ($data, $role, $active, $departmentIds): Model {
            $user = User::query()->create($data);

            $user->forceFill(['active' => $active])->save();

            app(AssignApplicationRole::class)->execute($user, $role);

            if ($role === AccessContext::ROLE_AGENT) {
                app(ManageDepartmentMembership::class)->execute($user, $departmentIds);
            }

            return $user->refresh();
        });
    }
}
