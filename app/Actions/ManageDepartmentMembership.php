<?php

namespace App\Actions;

use App\Actions\Concerns\TransactionalAction;
use App\Models\User;
use App\Support\Access\AccessContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class ManageDepartmentMembership
{
    use TransactionalAction;

    /**
     * @param  array<int, int|string>  $departmentIds
     */
    public function execute(User $member, array $departmentIds, ?User $actor = null): User
    {
        $actor ??= AccessContext::current()->user;

        $actorContext = new AccessContext($actor);

        if ($actor === null || ! $actorContext->isActive() || ! $actorContext->isAdmin()) {
            throw new AuthorizationException(
                'You are not authorized to manage department memberships.'
            );
        }

        $validated = Validator::make(
            ['department_ids' => $departmentIds],
            [
                'department_ids' => ['present', 'array'],
                'department_ids.*' => ['integer', 'distinct', 'exists:departments,id'],
            ]
        )->validate();

        $departmentIds = array_values(array_map(
            static fn (int|string $id): int => (int) $id,
            $validated['department_ids']
        ));

        return $this->executeTransaction(function () use (
            $member,
            $departmentIds
        ): User {
            $member = User::query()
                ->whereKey($member->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $memberContext = new AccessContext($member);

            if (! $memberContext->isSupervisor() && ! $memberContext->isAgent()) {
                throw ValidationException::withMessages([
                    'user' => 'Only Supervisor or Agent users can hold department memberships.',
                ]);
            }

            $member->departments()->sync($departmentIds);

            return $member->refresh();
        });
    }
}
