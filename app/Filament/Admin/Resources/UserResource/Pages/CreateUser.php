<?php

namespace App\Filament\Admin\Resources\UserResource\Pages;

use App\Actions\AssignApplicationRole;
use App\Filament\Admin\Resources\UserResource;
use App\Models\User;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateUser extends CreateRecord
{
    protected static string $resource = UserResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $role = $data['role'];
        $active = (bool) ($data['active'] ?? true);

        unset(
            $data['role'],
            $data['active'],
            $data['confirm_deactivation_without_reassignment'],
        );

        $user = User::query()->create($data);

        $user->forceFill(['active' => $active])->save();

        app(AssignApplicationRole::class)->execute($user, $role);

        return $user->refresh();
    }
}
