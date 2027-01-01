<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\CustomerAccountStatus;
use App\Enums\TicketStatus;
use App\Support\Access\AccessContext;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'active' => 'boolean',
        ];
    }

    public function departments(): BelongsToMany
    {
        return $this->belongsToMany(Department::class);
    }

    public function customerAccount(): HasOne
    {
        return $this->hasOne(CustomerAccount::class);
    }

    public function createdTickets(): HasMany
    {
        return $this->hasMany(Ticket::class, 'created_by_user_id');
    }

    public function assignedTickets(): HasMany
    {
        return $this->hasMany(Ticket::class, 'assignee_user_id');
    }

    /**
     * Every open ticket assigned to this user, whoever is signed in.
     */
    public function openAssignedTickets(): HasMany
    {
        return $this->assignedTickets()
            ->withoutGlobalScopes()
            ->whereNotIn('status', [TicketStatus::Resolved, TicketStatus::Closed]);
    }

    public function ticketComments(): HasMany
    {
        return $this->hasMany(TicketComment::class, 'author_user_id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class, 'uploader_user_id');
    }

    public function ticketActivities(): HasMany
    {
        return $this->hasMany(TicketActivity::class, 'actor_user_id');
    }

    public function canAccessPanel(Panel $panel): bool
    {
        if (! $this->active) {
            return false;
        }

        $role = $this->getRoleNames();

        if ($role->count() !== 1) {
            return false;
        }

        $roleName = $role->first();

        return match ($panel->getId()) {
            'admin' => $roleName === AccessContext::ROLE_ADMIN,
            'supervisor' => $roleName === AccessContext::ROLE_SUPERVISOR,
            'agent' => $roleName === AccessContext::ROLE_AGENT,
            'customer' => $roleName === AccessContext::ROLE_CUSTOMER
                && $this->customerAccount?->status === CustomerAccountStatus::Active,
            default => false,
        };
    }
}
