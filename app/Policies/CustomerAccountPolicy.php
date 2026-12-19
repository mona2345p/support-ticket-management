<?php

namespace App\Policies;

use App\Models\CustomerAccount;
use App\Models\User;

final class CustomerAccountPolicy extends Policy
{
    public function viewAny(User $user): bool
    {
        return $this->isActiveAdmin($this->contextFor($user));
    }

    public function view(User $user, CustomerAccount $account): bool
    {
        return $this->isActiveAdmin($this->contextFor($user));
    }

    public function create(User $user): bool
    {
        return $this->isActiveAdmin($this->contextFor($user));
    }

    public function update(User $user, CustomerAccount $account): bool
    {
        return $this->isActiveAdmin($this->contextFor($user));
    }

    public function approve(User $user, CustomerAccount $account): bool
    {
        return $this->isActiveAdmin($this->contextFor($user));
    }

    public function delete(User $user, CustomerAccount $account): bool
    {
        return false;
    }
}
