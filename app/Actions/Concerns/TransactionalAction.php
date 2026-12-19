<?php

namespace App\Actions\Concerns;

use App\Exceptions\TicketConcurrencyException;
use App\Models\Ticket;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

trait TransactionalAction
{
    protected function executeTransaction(callable $callback): mixed
    {
        return DB::transaction($callback);
    }

    protected function lockTicket(
        int|string $ticketId,
        int $expectedVersion,
    ): Model {
        $ticket = Ticket::query()
            ->whereKey($ticketId)
            ->lockForUpdate()
            ->firstOrFail();

        if ((int) $ticket->version !== $expectedVersion) {
            throw new TicketConcurrencyException(
                'This ticket was changed by another user. Refresh and try again.'
            );
        }

        return $ticket;
    }

    protected function incrementTicketVersion(Model $ticket): void
    {
        $ticket->version = (int) $ticket->version + 1;
        $ticket->save();
    }
}
