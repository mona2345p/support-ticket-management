<?php

namespace App\Policies;

use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\User;

final class TicketCommentPolicy extends Policy
{
    public function viewAny(User $user): bool
    {
        return $this->canAccessRecords($this->contextFor($user));
    }

    public function view(User $user, TicketComment $comment): bool
    {
        $context = $this->contextFor($user);

        return $this->canAccessRecords($context)
            && $context->visibility()->canViewTicketComment($comment);
    }

    public function create(User $user, ?Ticket $ticket = null): bool
    {
        $context = $this->contextFor($user);

        if (! $this->canAccessRecords($context)) {
            return false;
        }

        return $ticket === null
            || $context->visibility()->canViewTicket($ticket);
    }

    public function update(User $user, TicketComment $comment): bool
    {
        return false;
    }

    public function delete(User $user, TicketComment $comment): bool
    {
        return false;
    }
}
