<?php

namespace App\Actions\Concerns;

use App\Exceptions\TicketConcurrencyException;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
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

    protected function lockUser(User $user): User
    {
        return User::query()
            ->whereKey($user->getKey())
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * Lock the user with lockUser() first.
     *
     * @return Collection<int, Ticket>
     */
    protected function lockOpenAssignedTickets(User $user): Collection
    {
        return $user->openAssignedTickets()
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    protected function incrementTicketVersion(Model $ticket): void
    {
        $ticket->version = (int) $ticket->version + 1;
        $ticket->save();
    }
}
