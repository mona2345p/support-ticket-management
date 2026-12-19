<?php

namespace App\Listeners;

use App\Enums\CustomerAccountStatus;
use App\Events\CustomerVisibleReplyAdded as CustomerVisibleReplyAddedEvent;
use App\Events\TicketAssigned;
use App\Events\TicketStatusChanged;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\CustomerTicketStatusChanged;
use App\Notifications\CustomerVisibleReplyAdded as CustomerVisibleReplyAddedNotification;
use App\Notifications\TicketEvent;
use App\Support\Access\AccessContext;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Notifications\Notification;
use Throwable;

final class NotifyTicketEventRecipients implements ShouldHandleEventsAfterCommit, ShouldQueue
{
    public function handle(TicketAssigned|TicketStatusChanged|CustomerVisibleReplyAddedEvent $event): void
    {
        foreach ($this->staffRecipients($event) as $recipient) {
            $this->notify($recipient, new TicketEvent($event));
        }

        if ($event instanceof TicketStatusChanged) {
            foreach ($this->customerRecipients($event->customerId, $event->actorUserId) as $recipient) {
                $this->notify($recipient, new CustomerTicketStatusChanged($event));
            }

            return;
        }

        if ($event instanceof CustomerVisibleReplyAddedEvent) {
            foreach ($this->customerRecipients($event->customerId, $event->authorUserId) as $recipient) {
                $this->notify($recipient, new CustomerVisibleReplyAddedNotification($event));
            }
        }
    }

    /**
     * @return Collection<int, User>
     */
    private function staffRecipients(
        TicketAssigned|TicketStatusChanged|CustomerVisibleReplyAddedEvent $event,
    ): Collection {
        return match ($event::class) {
            TicketAssigned::class => $this->assigneeRecipients(
                $event->assigneeUserId,
                $event->departmentId,
                $event->actorUserId,
            ),
            TicketStatusChanged::class => $this->assigneeRecipients(
                $event->assigneeUserId,
                $event->departmentId,
                $event->actorUserId,
            )
                ->merge($this->staffCreatorRecipients(
                    $event->creatorUserId,
                    $event->departmentId,
                    $event->actorUserId,
                ))
                ->unique()
                ->values(),
            CustomerVisibleReplyAddedEvent::class => $this->assigneeRecipients(
                $event->assigneeUserId,
                $this->replyDepartmentId($event),
                $event->authorUserId,
            ),
        };
    }

    /**
     * @return Collection<int, User>
     */
    private function assigneeRecipients(
        ?int $assigneeUserId,
        ?int $departmentId,
        int $actorUserId,
    ): Collection {
        if ($assigneeUserId === null || $departmentId === null || $assigneeUserId === $actorUserId) {
            return new Collection;
        }

        return User::query()
            ->whereKey($assigneeUserId)
            ->where('active', true)
            ->whereHas('roles', static function (Builder $query): void {
                $query->where('name', AccessContext::ROLE_AGENT);
            })
            ->whereHas('departments', static function (Builder $query) use ($departmentId): void {
                $query->whereKey($departmentId);
            })
            ->get()
            ->filter(static function (User $user) use ($departmentId): bool {
                $context = new AccessContext($user);

                return $context->isActive()
                    && $context->isAgent()
                    && in_array($departmentId, $context->departmentIds(), true);
            });
    }

    /**
     * @return Collection<int, User>
     */
    private function staffCreatorRecipients(
        int $creatorUserId,
        int $departmentId,
        int $actorUserId,
    ): Collection {
        if ($creatorUserId === $actorUserId) {
            return new Collection;
        }

        return User::query()
            ->whereKey($creatorUserId)
            ->where('active', true)
            ->whereHas('roles', static function (Builder $query): void {
                $query->whereIn('name', [
                    AccessContext::ROLE_ADMIN,
                    AccessContext::ROLE_SUPERVISOR,
                    AccessContext::ROLE_AGENT,
                ]);
            })
            ->get()
            ->filter(static function (User $user) use ($departmentId): bool {
                $context = new AccessContext($user);

                if (! $context->isActive() || ! ($context->isAdmin() || $context->isSupervisor() || $context->isAgent())) {
                    return false;
                }

                return ! ($context->isSupervisor() || $context->isAgent())
                    || in_array($departmentId, $context->departmentIds(), true);
            });
    }

    /**
     * @return Collection<int, User>
     */
    private function customerRecipients(int $customerId, int $actorUserId): Collection
    {
        return User::query()
            ->where('active', true)
            ->whereKeyNot($actorUserId)
            ->whereHas('customerAccount', static function (Builder $query) use ($customerId): void {
                $query->where('customer_id', $customerId)
                    ->where('status', CustomerAccountStatus::Active);
            })
            ->get()
            ->filter(static function (User $user) use ($customerId): bool {
                $context = new AccessContext($user);

                return $context->isActive()
                    && $context->isCustomer()
                    && $context->isCustomerAccountActive()
                    && $context->customerId() === $customerId;
            });
    }

    private function replyDepartmentId(CustomerVisibleReplyAddedEvent $event): ?int
    {
        $departmentId = Ticket::withoutGlobalScopes()
            ->whereKey($event->ticketId)
            ->value('department_id');

        return $departmentId !== null ? (int) $departmentId : null;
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
