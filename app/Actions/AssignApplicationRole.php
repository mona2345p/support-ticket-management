<?php

namespace App\Actions;

use App\Actions\Concerns\TransactionalAction;
use App\Enums\CustomerAccountStatus;
use App\Models\User;
use App\Support\Access\AccessContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class AssignApplicationRole
{
    use TransactionalAction;

    /**
     * @var array<int, string>
     */
    private const STAFF_ROLES = [
        AccessContext::ROLE_ADMIN,
        AccessContext::ROLE_SUPERVISOR,
        AccessContext::ROLE_AGENT,
    ];

    /**
     * @var array<int, string>
     */
    private const APPLICATION_ROLES = [
        AccessContext::ROLE_ADMIN,
        AccessContext::ROLE_SUPERVISOR,
        AccessContext::ROLE_AGENT,
        AccessContext::ROLE_CUSTOMER,
    ];

    /**
     * Department IDs are used only for the Agent role, and are saved together
     * with it. Without them, an Agent keeps the memberships they already have.
     *
     * @param  array<int, int|string>|null  $departmentIds
     */
    public function execute(User $user, string $role, ?User $actor = null, ?array $departmentIds = null): User
    {
        $actor ??= AccessContext::current()->user;

        return $this->executeTransaction(function () use ($user, $role, $actor, $departmentIds): User {
            $this->lockActorAndUser($actor, $user);
            $user->refresh();

            $this->assertCanAssign($user, $role);

            $isRoleChange = $user->getRoleNames()->all() !== [$role];
            $isLeavingAgentRole = $user->hasRole(AccessContext::ROLE_AGENT)
                && $role !== AccessContext::ROLE_AGENT;
            $clearsDepartments = $isLeavingAgentRole || (
                $isRoleChange
                && in_array($role, [AccessContext::ROLE_ADMIN, AccessContext::ROLE_CUSTOMER], true)
            );

            if ($isRoleChange && $role === AccessContext::ROLE_CUSTOMER) {
                $this->assertHasUsableCustomerAccount($user);
            }

            if ($isLeavingAgentRole) {
                $this->assertHasNoOpenTickets($user);
            }

            $user->syncRoles([$role]);

            if ($clearsDepartments) {
                $user->departments()->detach();
            }

            if ($role === AccessContext::ROLE_AGENT) {
                $this->saveAgentDepartments($user, $departmentIds);
            }

            return $user->refresh();
        });
    }

    /**
     * Public registration only: nobody is signed in, so this accepts just the
     * user created in this request, and gives no role other than Customer.
     */
    public function assignCustomerRoleToNewUser(User $user): User
    {
        return $this->executeTransaction(function () use ($user): User {
            $this->lockUser($user);
            $user->refresh();

            if (! $user->wasRecentlyCreated || $user->roles()->exists()) {
                throw new AuthorizationException('Only a newly registered user can receive the Customer role this way.');
            }

            $this->assertHasUsableCustomerAccount($user);

            $user->syncRoles([AccessContext::ROLE_CUSTOMER]);

            return $user->refresh();
        });
    }

    public function assertCanAssign(User $user, string $role): void
    {
        $validated = Validator::make(
            ['role' => $role],
            [
                'role' => [
                    'required',
                    'string',
                    Rule::in(self::APPLICATION_ROLES),
                ],
            ]
        )->validate();

        $role = $validated['role'];

        if (
            in_array($role, self::STAFF_ROLES, true)
            && $this->hasCustomerIdentity($user)
        ) {
            throw ValidationException::withMessages([
                'role' => 'A Customer account cannot be converted directly into a staff role. Create a separate staff user account instead.',
            ]);
        }
    }

    /**
     * Both rows are locked in one query, in ID order, so two Admins changing
     * each other cannot deadlock.
     */
    private function lockActorAndUser(?User $actor, User $user): void
    {
        $userIds = collect([$actor?->getKey(), $user->getKey()])->filter()->unique()->sort()->values()->all();

        $lockedUsers = User::query()
            ->whereKey($userIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $actorContext = new AccessContext($lockedUsers->firstWhere('id', $actor?->getKey()));

        if (! $actorContext->isActive() || ! $actorContext->isAdmin()) {
            throw new AuthorizationException('You are not authorized to assign application roles.');
        }

        $lockedUsers->findOrFail($user->getKey());
    }

    /**
     * @param  array<int, int|string>|null  $departmentIds
     */
    private function saveAgentDepartments(User $user, ?array $departmentIds): void
    {
        if ($departmentIds !== null) {
            app(ManageDepartmentMembership::class)->saveForAuthorizedRoleChange($user, $departmentIds);

            return;
        }

        if ($user->departments()->allRelatedIds()->isEmpty()) {
            throw ValidationException::withMessages([
                'department_ids' => 'An Agent must belong to at least one department.',
            ]);
        }
    }

    private function assertHasUsableCustomerAccount(User $user): void
    {
        $account = $user->customerAccount()->lockForUpdate()->first();

        if (! in_array($account?->status, [CustomerAccountStatus::Pending, CustomerAccountStatus::Active], true)) {
            throw ValidationException::withMessages([
                'role' => 'A user can become a Customer only with a linked Pending or Active customer account.',
            ]);
        }
    }

    private function assertHasNoOpenTickets(User $user): void
    {
        if ($this->lockOpenAssignedTickets($user)->isNotEmpty()) {
            throw ValidationException::withMessages([
                'role' => 'This Agent has open tickets. Reassign them before changing the role.',
            ]);
        }
    }

    public function hasCustomerIdentity(User $user): bool
    {
        return $user->hasRole(AccessContext::ROLE_CUSTOMER)
            || $user->customerAccount()->exists();
    }
}
