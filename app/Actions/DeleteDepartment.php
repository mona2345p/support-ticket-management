<?php

namespace App\Actions;

use App\Actions\Concerns\TransactionalAction;
use App\Models\Department;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Access\AccessContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class DeleteDepartment
{
    use TransactionalAction;

    /**
     * Rows are locked as users, department, then tickets, like the other actions.
     */
    public function execute(Department $department, ?User $actor = null): void
    {
        $actor ??= AccessContext::current()->user;

        // Read before the transaction, so that its first read is a locking one.
        $knownMemberIds = DB::table('department_user')
            ->where('department_id', $department->getKey())
            ->pluck('user_id')
            ->all();

        $this->executeTransaction(function () use ($department, $actor, $knownMemberIds): void {
            $lockedUsers = $this->lockActorAndMembers($actor, $knownMemberIds);

            $department = Department::withoutGlobalScopes()
                ->whereKey($department->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $memberIds = DB::table('department_user')
                ->where('department_id', $department->getKey())
                ->lockForUpdate()
                ->pluck('user_id');

            if ($memberIds->diff($lockedUsers->modelKeys())->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'members' => 'The members of this department just changed. Try again.',
                ]);
            }

            $this->assertHasNoTickets($department);
            $this->assertNoAgentLosesLastDepartment($department, $lockedUsers->only($memberIds->all()));

            $department->delete();
        });
    }

    /**
     * Every member is locked, not only Agents, because another member could
     * become an Agent at the same time.
     *
     * @param  array<int, int>  $memberIds
     * @return Collection<int, User>
     */
    private function lockActorAndMembers(?User $actor, array $memberIds): Collection
    {
        $lockedUsers = User::query()
            ->whereKey(collect([$actor?->getKey(), ...$memberIds])->filter()->unique()->sort()->values()->all())
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $actorContext = new AccessContext($lockedUsers->firstWhere('id', $actor?->getKey()));

        if (! $actorContext->isActive() || ! $actorContext->isAdmin()) {
            throw new AuthorizationException('You are not authorized to delete departments.');
        }

        return $lockedUsers;
    }

    private function assertHasNoTickets(Department $department): void
    {
        $ticket = Ticket::withoutGlobalScopes()
            ->where('department_id', $department->getKey())
            ->sharedLock()
            ->first(['id']);

        if ($ticket !== null) {
            throw ValidationException::withMessages([
                'tickets' => 'Reassign or remove this department\'s tickets before deleting it.',
            ]);
        }
    }

    /**
     * @param  Collection<int, User>  $members
     */
    private function assertNoAgentLosesLastDepartment(Department $department, Collection $members): void
    {
        $agentIds = $members
            ->load('roles')
            ->filter(fn (User $member): bool => $member->hasRole(AccessContext::ROLE_AGENT))
            ->modelKeys();

        if ($agentIds === []) {
            return;
        }

        $agentIdsWithAnotherDepartment = DB::table('department_user')
            ->whereIn('user_id', $agentIds)
            ->where('department_id', '!=', $department->getKey())
            ->sharedLock()
            ->pluck('user_id');

        if (collect($agentIds)->diff($agentIdsWithAnotherDepartment)->isNotEmpty()) {
            throw ValidationException::withMessages([
                'agents' => 'Every Agent needs at least one department. Give its Agents another department before deleting it.',
            ]);
        }
    }
}
