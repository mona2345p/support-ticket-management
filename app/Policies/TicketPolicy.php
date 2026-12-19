<?php

namespace App\Policies;

use App\Models\Ticket;
use App\Models\User;

final class TicketPolicy extends Policy
{
    public function viewAny(User $user): bool
    {
        return $this->canAccessRecords($this->contextFor($user));
    }

    public function view(User $user, Ticket $ticket): bool
    {
        $context = $this->contextFor($user);

        return $this->canAccessRecords($context)
            && $context->visibility()->canViewTicket($ticket);
    }

    public function create(User $user): bool
    {
        return $this->canAccessRecords($this->contextFor($user));
    }

    public function update(User $user, Ticket $ticket): bool
    {
        $context = $this->contextFor($user);

        return $this->isActiveStaff($context)
            && $context->visibility()->canViewTicket($ticket);
    }

    public function assign(User $user, Ticket $ticket): bool
    {
        $context = $this->contextFor($user);

        if (! $context->isActive()) {
            return false;
        }

        if ($context->isAdmin()) {
            return true;
        }

        return $context->isSupervisor()
            && $context->visibility()->canViewTicket($ticket);
    }

    public function changeStatus(User $user, Ticket $ticket): bool
    {
        $context = $this->contextFor($user);

        return $this->isActiveStaff($context)
            && $context->visibility()->canViewTicket($ticket);
    }

    public function viewHistory(User $user, Ticket $ticket): bool
    {
        return $this->view($user, $ticket);
    }

    public function delete(User $user, Ticket $ticket): bool
    {
        return false;
    }
}
