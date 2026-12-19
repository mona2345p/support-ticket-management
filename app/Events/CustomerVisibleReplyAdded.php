<?php

namespace App\Events;

use DateTimeInterface;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final class CustomerVisibleReplyAdded implements ShouldDispatchAfterCommit
{
    public function __construct(
        public readonly int $ticketId,
        public readonly int $commentId,
        public readonly int $customerId,
        public readonly ?int $assigneeUserId,
        public readonly int $authorUserId,
        public readonly DateTimeInterface $repliedAt,
    ) {}
}
