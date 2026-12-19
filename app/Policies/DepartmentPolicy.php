<?php

namespace App\Policies;

use App\Models\Department;
use App\Models\User;

final class DepartmentPolicy extends Policy
{
    public function viewAny(User $user): bool
    {
        return $this->isActiveStaff($this->contextFor($user));
    }

    public function view(User $user, Department $department): bool
    {
        $context = $this->contextFor($user);

        if (! $context->isActive()) {
            return false;
        }

        if ($context->isAdmin()) {
            return true;
        }

        if ($context->isSupervisor()) {
            return in_array((int) $department->getKey(), $context->departmentIds(), true);
        }

        if ($context->isAgent()) {
            $userId = $context->id();

            return $userId !== null
                && $department->tickets()->where('assignee_user_id', $userId)->exists();
        }

        if ($context->isCustomer()) {
            if (! $context->isCustomerAccountActive()) {
                return false;
            }

            $customerId = $context->customerId();

            return $customerId !== null
                && $department->tickets()->where('customer_id', $customerId)->exists();
        }

        return false;
    }

    public function create(User $user): bool
    {
        return $this->isActiveAdmin($this->contextFor($user));
    }

    public function update(User $user, Department $department): bool
    {
        return $this->isActiveAdmin($this->contextFor($user));
    }

    public function delete(User $user, Department $department): bool
    {
        return $this->isActiveAdmin($this->contextFor($user));
    }
}
