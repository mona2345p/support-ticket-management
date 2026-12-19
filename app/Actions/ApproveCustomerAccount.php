<?php

namespace App\Actions;

use App\Actions\Concerns\TransactionalAction;
use App\Enums\CustomerAccountStatus;
use App\Models\CustomerAccount;
use App\Models\User;
use App\Support\Access\AccessContext;
use Illuminate\Auth\Access\AuthorizationException;

final class ApproveCustomerAccount
{
    use TransactionalAction;

    public function execute(CustomerAccount $account, User $actor): CustomerAccount
    {
        $context = new AccessContext($actor);

        if (! $context->isAdmin() || ! $context->isActive()) {
            throw new AuthorizationException('Only active Admin users can approve customer accounts.');
        }

        return $this->executeTransaction(function () use ($account, $actor): CustomerAccount {
            $locked = CustomerAccount::query()
                ->whereKey($account->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === CustomerAccountStatus::Active) {
                return $locked;
            }

            $locked->status = CustomerAccountStatus::Active;
            $locked->approved_by_user_id = $actor->getKey();
            $locked->approved_at = now();
            $locked->save();

            return $locked->refresh();
        });
    }
}
