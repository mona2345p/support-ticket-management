<?php

namespace App\Notifications;

use App\Events\TicketAssigned;
use App\Events\TicketCreated;
use App\Events\TicketStatusChanged;
use App\Models\User;
use App\Support\Access\AccessContext;
use Illuminate\Notifications\Notification;

final class SupervisorTicketEvent extends Notification
{
    public function __construct(
        public readonly TicketCreated|TicketAssigned|TicketStatusChanged $event,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        $context = new AccessContext($notifiable instanceof User ? $notifiable : null);

        if (
            ! $context->isActive()
            || ! $context->isSupervisor()
            || $context->id() === $this->actorUserId()
            || ! in_array($this->event->departmentId, $context->departmentIds(), true)
        ) {
            return [];
        }

        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $data = match ($this->event::class) {
            TicketCreated::class => [
                'event' => 'ticket_created',
                'ticket_id' => $this->event->ticketId,
                'department_id' => $this->event->departmentId,
                'priority' => $this->event->priority->value,
                'creator_user_id' => $this->event->creatorUserId,
            ],
            TicketAssigned::class => [
                'event' => 'ticket_assigned',
                'ticket_id' => $this->event->ticketId,
                'assignee_user_id' => $this->event->assigneeUserId,
            ],
            TicketStatusChanged::class => [
                'event' => 'ticket_status_changed',
                'ticket_id' => $this->event->ticketId,
                'previous_status' => $this->event->previousStatus->value,
                'status' => $this->event->newStatus->value,
            ],
        };

        return array_filter($data, static fn (mixed $value): bool => $value !== null);
    }

    private function actorUserId(): int
    {
        return match ($this->event::class) {
            TicketCreated::class => $this->event->creatorUserId,
            TicketAssigned::class, TicketStatusChanged::class => $this->event->actorUserId,
        };
    }
}
