<?php

namespace App\Notifications;

use App\Events\TicketStatusChanged;
use App\Models\User;
use App\Support\Access\AccessContext;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class CustomerTicketStatusChanged extends Notification
{
    public function __construct(
        public readonly TicketStatusChanged $event,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        $context = new AccessContext($notifiable instanceof User ? $notifiable : null);

        if (
            ! $context->isActive()
            || ! $context->isCustomer()
            || ! $context->isCustomerAccountActive()
            || $context->id() === $this->event->actorUserId
            || $context->customerId() !== $this->event->customerId
        ) {
            return [];
        }

        return ['database', 'mail'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'event' => 'ticket_status_changed',
            'ticket_id' => $this->event->ticketId,
            'previous_status' => $this->event->previousStatus->value,
            'status' => $this->event->newStatus->value,
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Ticket #'.$this->event->ticketId.' status updated')
            ->greeting('Hello '.$notifiable->name)
            ->line(
                'Your support ticket #'
                .$this->event->ticketId
                .' changed status from '
                .$this->event->previousStatus->value
                .' to '
                .$this->event->newStatus->value
                .'.'
            )
            ->line('You can review the latest update in your customer account.');
    }
}
