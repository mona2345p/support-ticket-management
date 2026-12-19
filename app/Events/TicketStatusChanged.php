<?php

namespace App\Events;

use App\Enums\TicketStatus;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final class TicketStatusChanged implements ShouldDispatchAfterCommit
{
    public function __construct(
        public readonly int $ticketId,
        public readonly int $customerId,
        public readonly int $departmentId,
        public readonly ?int $assigneeUserId,
        public readonly int $creatorUserId,
        public readonly TicketStatus $previousStatus,
        public readonly TicketStatus $newStatus,
        public readonly int $actorUserId,
    ) {}
}
