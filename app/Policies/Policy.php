<?php

namespace App\Policies;

use App\Models\User;
use App\Support\Access\AccessContext;

abstract class Policy
{
    public function __construct(protected readonly ?AccessContext $context = null) {}

    protected function contextFor(User $user): AccessContext
    {
        if ($this->context !== null && $this->context->user?->is($user)) {
            return $this->context;
        }

        return new AccessContext($user);
    }

    protected function isActiveAdmin(AccessContext $context): bool
    {
        return $context->isActive() && $context->isAdmin();
    }

    protected function isActiveStaff(AccessContext $context): bool
    {
        return $context->isActive()
            && ($context->isAdmin() || $context->isSupervisor() || $context->isAgent());
    }

    protected function isActiveCustomer(AccessContext $context): bool
    {
        return $context->isActive()
            && $context->isCustomer()
            && $context->isCustomerAccountActive();
    }

    protected function canAccessRecords(AccessContext $context): bool
    {
        return $this->isActiveStaff($context) || $this->isActiveCustomer($context);
    }
}
