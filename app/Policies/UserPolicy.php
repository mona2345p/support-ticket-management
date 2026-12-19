<?php

namespace App\Policies;

use App\Models\User;

final class UserPolicy extends Policy
{
    public function viewAny(User $user): bool
    {
        return $this->isActiveAdmin($this->contextFor($user));
    }

    public function view(User $user, User $model): bool
    {
        return $this->isActiveAdmin($this->contextFor($user));
    }

    public function create(User $user): bool
    {
        return $this->isActiveAdmin($this->contextFor($user));
    }

    public function update(User $user, User $model): bool
    {
        return $this->isActiveAdmin($this->contextFor($user));
    }

    public function assignRole(User $user, User $model): bool
    {
        return $this->isActiveAdmin($this->contextFor($user));
    }

    public function delete(User $user, User $model): bool
    {
        return false;
    }
}
