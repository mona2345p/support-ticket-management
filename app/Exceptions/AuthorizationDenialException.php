<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Throwable;

class AuthorizationDenialException extends AccessDeniedHttpException
{
    public function __construct(
        string $message = 'You are not authorized to perform this action.',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $previous);
    }
}
