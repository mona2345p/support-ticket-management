<?php

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final class TicketAssigned implements ShouldDispatchAfterCommit
{
    public function __construct(
        public readonly int $ticketId,
        public readonly int $departmentId,
        public readonly ?int $assigneeUserId,
        public readonly int $actorUserId,
    ) {}
}
