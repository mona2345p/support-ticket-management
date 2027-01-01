<?php

namespace App\Actions;

use App\Actions\Concerns\TransactionalAction;
use App\Models\Department;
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

        return $this->executeTransaction(
            fn (): User => $this->saveMemberships($this->lockActorAndMember($actor, $member), $departmentIds)
        );
    }

    /**
     * For AssignApplicationRole only: it has already locked and authorized the
     * Admin in the same transaction. An Admin changing their own role to Agent
     * is no longer an Admin here, so the check in execute() would refuse them.
     *
     * @param  array<int, int|string>  $departmentIds
     */
    public function saveForAuthorizedRoleChange(User $agent, array $departmentIds): User
    {
        return $this->executeTransaction(function () use ($agent, $departmentIds): User {
            $agent = $this->lockUser($agent);

            if (! (new AccessContext($agent))->isAgent()) {
                throw new AuthorizationException(
                    'You are not authorized to manage department memberships.'
                );
            }

            return $this->saveMemberships($agent, $departmentIds);
        });
    }

    /**
     * Both rows are locked in one query, in ID order, so two Admins changing
     * each other cannot deadlock.
     */
    private function lockActorAndMember(?User $actor, User $member): User
    {
        $lockedUsers = User::query()
            ->whereKey(collect([$actor?->getKey(), $member->getKey()])->filter()->unique()->sort()->values()->all())
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $actorContext = new AccessContext($lockedUsers->firstWhere('id', $actor?->getKey()));

        if (! $actorContext->isActive() || ! $actorContext->isAdmin()) {
            throw new AuthorizationException(
                'You are not authorized to manage department memberships.'
            );
        }

        return $lockedUsers->findOrFail($member->getKey());
    }

    /**
     * The member must already be locked.
     *
     * @param  array<int, int|string>  $departmentIds
     */
    private function saveMemberships(User $member, array $departmentIds): User
    {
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

        $memberContext = new AccessContext($member);

        if (! $memberContext->isSupervisor() && ! $memberContext->isAgent()) {
            throw ValidationException::withMessages([
                'user' => 'Only Supervisor or Agent users can hold department memberships.',
            ]);
        }

        $this->lockDepartments($departmentIds);

        if ($memberContext->isAgent()) {
            $this->assertAgentCanHaveDepartments($member, $departmentIds);
        }

        $member->departments()->sync($departmentIds);

        return $member->refresh();
    }

    /**
     * Keeps the selected departments from being deleted until the memberships are saved.
     *
     * @param  array<int, int>  $departmentIds
     */
    private function lockDepartments(array $departmentIds): void
    {
        if ($departmentIds === []) {
            return;
        }

        $lockedIds = Department::withoutGlobalScopes()
            ->whereKey($departmentIds)
            ->orderBy('id')
            ->sharedLock()
            ->pluck('id')
            ->all();

        $errors = [];

        foreach (array_diff($departmentIds, $lockedIds) as $index => $missingId) {
            $errors["department_ids.{$index}"] = 'This department no longer exists.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @param  array<int, int>  $departmentIds
     */
    private function assertAgentCanHaveDepartments(User $agent, array $departmentIds): void
    {
        if ($departmentIds === []) {
            throw ValidationException::withMessages([
                'department_ids' => 'An Agent must belong to at least one department.',
            ]);
        }

        $removedIds = $agent->departments()->allRelatedIds()->diff($departmentIds);

        if ($removedIds->isEmpty()) {
            return;
        }

        if ($this->lockOpenAssignedTickets($agent)->whereIn('department_id', $removedIds)->isNotEmpty()) {
            throw ValidationException::withMessages([
                'department_ids' => 'This Agent has open tickets in a department being removed. Reassign them first.',
            ]);
        }
    }
}
