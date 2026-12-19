<?php

namespace App\Notifications;

use App\Events\CustomerVisibleReplyAdded;
use App\Events\TicketAssigned;
use App\Events\TicketStatusChanged;
use Illuminate\Notifications\Notification;

final class TicketEvent extends Notification
{
    public function __construct(
        public readonly TicketAssigned|TicketStatusChanged|CustomerVisibleReplyAdded $event,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $data = match ($this->event::class) {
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
            CustomerVisibleReplyAdded::class => [
                'event' => 'customer_visible_reply_added',
                'ticket_id' => $this->event->ticketId,
                'reply_author_user_id' => $this->event->authorUserId,
                'replied_at' => $this->event->repliedAt->format(DATE_ATOM),
            ],
        };

        return array_filter($data, static fn (mixed $value): bool => $value !== null);
    }
}
