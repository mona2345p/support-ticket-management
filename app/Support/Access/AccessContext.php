<?php

namespace App\Support\Access;

use App\Enums\CustomerAccountStatus;
use App\Models\User;
use App\Scopes\VisibleDepartmentScope;
use Illuminate\Support\Facades\Auth;

final class AccessContext
{
    public const ROLE_ADMIN = 'Admin';

    public const ROLE_SUPERVISOR = 'Supervisor';

    public const ROLE_AGENT = 'Agent';

    public const ROLE_CUSTOMER = 'Customer';

    private ?string $role;

    private ?array $departmentIds = null;

    private bool $customerIdResolved = false;

    private ?int $customerId = null;

    private ?Visibility $visibility = null;

    public function __construct(public readonly ?User $user = null)
    {
        $roles = $this->user?->getRoleNames();

        $this->role = ($roles !== null && $roles->count() === 1) ? $roles->first() : null;
    }

    public static function current(): self
    {
        $user = Auth::user();

        return new self($user instanceof User ? $user : null);
    }

    public function isAuthenticated(): bool
    {
        return $this->user !== null;
    }

    public function id(): ?int
    {
        if ($this->user === null || $this->user->getKey() === null) {
            return null;
        }

        return (int) $this->user->getKey();
    }

    public function role(): ?string
    {
        return $this->role;
    }

    public function panel(): ?string
    {
        return $this->role === null ? null : strtolower($this->role);
    }

    public function isAdmin(): bool
    {
        return $this->role === self::ROLE_ADMIN;
    }

    public function isSupervisor(): bool
    {
        return $this->role === self::ROLE_SUPERVISOR;
    }

    public function isAgent(): bool
    {
        return $this->role === self::ROLE_AGENT;
    }

    public function isCustomer(): bool
    {
        return $this->role === self::ROLE_CUSTOMER;
    }

    public function isActive(): bool
    {
        return (bool) ($this->user?->active ?? false);
    }

    public function isCustomerAccountActive(): bool
    {
        return $this->user?->customerAccount?->status === CustomerAccountStatus::Active;
    }

    public function departmentIds(): array
    {
        if ($this->departmentIds === null) {
            $this->departmentIds = $this->user === null
                ? []
                : $this->user->departments()->withoutGlobalScope(VisibleDepartmentScope::class)->pluck('departments.id')->map(static fn ($id): int => (int) $id)->all();
        }

        return $this->departmentIds;
    }

    public function customerId(): ?int
    {
        if (! $this->customerIdResolved) {
            $this->customerIdResolved = true;
            $customerId = $this->user?->customerAccount()->value('customer_id');

            $this->customerId = $customerId !== null ? (int) $customerId : null;
        }

        return $this->customerId;
    }

    public function visibility(): Visibility
    {
        return $this->visibility ??= new Visibility($this);
    }
}
