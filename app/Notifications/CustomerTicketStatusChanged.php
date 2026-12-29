<?php

namespace App\Notifications;

use App\Events\TicketStatusChanged;
use App\Models\User;
use App\Support\Access\AccessContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class CustomerTicketStatusChanged extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var array<int, int>
     */
    public array $backoff = [60, 300];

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
     * Queued jobs do not re-run via(), so recheck access before each send.
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return in_array($channel, $this->via($notifiable), true);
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
