<?php

namespace App\Support\History;

use App\Models\Ticket;
use App\Models\TicketActivity;
use App\Models\User;

final class TicketHistoryRecorder
{
    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function record(
        Ticket $ticket,
        User $actor,
        string $event,
        ?array $before = null,
        ?array $after = null,
    ): TicketActivity {
        $activity = new TicketActivity;

        $activity->forceFill([
            'ticket_id' => $ticket->id,
            'actor_user_id' => $actor->id,
            'event' => $event,
            'before' => $before,
            'after' => $after,
        ]);

        $activity->save();

        return $activity;
    }
}
