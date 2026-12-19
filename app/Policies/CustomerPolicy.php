<?php

namespace App\Policies;

use App\Models\Customer;
use App\Models\User;

final class CustomerPolicy extends Policy
{
    public function viewAny(User $user): bool
    {
        return $this->isActiveStaff($this->contextFor($user));
    }

    public function view(User $user, Customer $customer): bool
    {
        $context = $this->contextFor($user);

        return $this->canAccessRecords($context)
            && $context->visibility()->canViewCustomer($customer);
    }

    public function create(User $user): bool
    {
        return $this->isActiveAdmin($this->contextFor($user));
    }

    public function update(User $user, Customer $customer): bool
    {
        return $this->isActiveAdmin($this->contextFor($user));
    }

    public function delete(User $user, Customer $customer): bool
    {
        return false;
    }
}
