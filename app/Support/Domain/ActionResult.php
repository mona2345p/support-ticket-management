<?php

namespace App\Support\Domain;

final readonly class ActionResult
{
    private function __construct(
        public bool $successful,
        public mixed $data = null,
        public ?string $message = null,
    ) {}

    public static function success(
        mixed $data = null,
        ?string $message = null,
    ): self {
        return new self(true, $data, $message);
    }

    public static function failure(
        string $message,
        mixed $data = null,
    ): self {
        return new self(false, $data, $message);
    }

    public function isSuccess(): bool
    {
        return $this->successful;
    }

    public function isFailure(): bool
    {
        return ! $this->successful;
    }
}
