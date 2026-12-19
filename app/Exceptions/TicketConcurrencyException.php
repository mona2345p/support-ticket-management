<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

class TicketConcurrencyException extends ConflictHttpException
{
    public function __construct(
        string $message = 'This ticket was updated by another user. Refresh the ticket and try again.',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $previous);
    }
}
