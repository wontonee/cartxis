<?php

namespace Cartxis\Cashfree\Exceptions;

use RuntimeException;

/**
 * Raised when the Cashfree API rejects a request or cannot be reached.
 */
class CashfreeException extends RuntimeException
{
    public function __construct(
        string $message,
        protected int $statusCode = 0,
        protected ?string $errorCode = null,
        protected array $body = [],
    ) {
        parent::__construct($message, $statusCode);
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * Cashfree error code (e.g. `order_already_exists`).
     */
    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }

    public function getBody(): array
    {
        return $this->body;
    }
}
