<?php

namespace App\Notifications;

use App\Events\CustomerVisibleReplyAdded as CustomerVisibleReplyAddedEvent;
use App\Models\User;
use App\Support\Access\AccessContext;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class CustomerVisibleReplyAdded extends Notification
{
    public function __construct(
        public readonly CustomerVisibleReplyAddedEvent $event,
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
            || $context->id() === $this->event->authorUserId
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
            'event' => 'customer_visible_reply_added',
            'ticket_id' => $this->event->ticketId,
            'reply_author_user_id' => $this->event->authorUserId,
            'replied_at' => $this->event->repliedAt->format(DATE_ATOM),
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('New reply on ticket #'.$this->event->ticketId)
            ->greeting('Hello '.$notifiable->name)
            ->line(
                'A support team member added a new reply to your support ticket #'
                .$this->event->ticketId
                .' at '
                .$this->event->repliedAt->format('Y-m-d H:i T')
                .'.'
            )
            ->line('You can review the reply in your customer account.');
    }
}
