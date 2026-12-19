<?php

namespace App\Listeners;

use App\Events\TicketAssigned;
use App\Events\TicketCreated;
use App\Events\TicketStatusChanged;
use App\Models\User;
use App\Notifications\SupervisorTicketEvent;
use App\Support\Access\AccessContext;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Notifications\Notification;
use Throwable;

final class NotifySupervisorTicketEvent implements ShouldHandleEventsAfterCommit, ShouldQueue
{
    public function handle(TicketCreated|TicketAssigned|TicketStatusChanged $event): void
    {
        foreach ($this->supervisorRecipients($event->departmentId, $this->actorUserId($event)) as $recipient) {
            $this->notify($recipient, new SupervisorTicketEvent($event));
        }
    }

    /**
     * @return Collection<int, User>
     */
    private function supervisorRecipients(int $departmentId, int $actorUserId): Collection
    {
        return User::query()
            ->where('active', true)
            ->whereKeyNot($actorUserId)
            ->whereHas('roles', static function (Builder $query): void {
                $query->where('name', AccessContext::ROLE_SUPERVISOR);
            })
            ->whereHas('departments', static function (Builder $query) use ($departmentId): void {
                $query->whereKey($departmentId);
            })
            ->get()
            ->filter(static function (User $user) use ($departmentId): bool {
                $context = new AccessContext($user);

                return $context->isActive()
                    && $context->isSupervisor()
                    && in_array($departmentId, $context->departmentIds(), true);
            });
    }

    private function actorUserId(TicketCreated|TicketAssigned|TicketStatusChanged $event): int
    {
        return match ($event::class) {
            TicketCreated::class => $event->creatorUserId,
            TicketAssigned::class, TicketStatusChanged::class => $event->actorUserId,
        };
    }

    private function notify(User $notifiable, Notification $notification): void
    {
        try {
            $notifiable->notify($notification);
        } catch (Throwable) {
            return;
        }
    }
}
