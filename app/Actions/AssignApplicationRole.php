<?php

namespace App\Actions;

use App\Actions\Concerns\TransactionalAction;
use App\Models\User;
use App\Support\Access\AccessContext;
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

    public function execute(User $user, string $role): User
    {
        return $this->executeTransaction(function () use ($user, $role): User {
            $user->refresh();

            $this->assertCanAssign($user, $role);

            $user->syncRoles([$role]);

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

    public function hasCustomerIdentity(User $user): bool
    {
        return $user->hasRole(AccessContext::ROLE_CUSTOMER)
            || $user->customerAccount()->exists();
    }
}
