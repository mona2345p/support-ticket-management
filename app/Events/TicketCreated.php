<?php

namespace App\Events;

use App\Enums\TicketPriority;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final class TicketCreated implements ShouldDispatchAfterCommit
{
    public function __construct(
        public readonly int $ticketId,
        public readonly int $customerId,
        public readonly int $departmentId,
        public readonly int $creatorUserId,
        public readonly TicketPriority $priority,
    ) {}
}
