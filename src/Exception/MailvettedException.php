<?php

declare(strict_types=1);

namespace Mailvetted\Exception;

/** Base class. getStatus() is the HTTP status (0 for network errors), getErrorCode() the API error code. */
class MailvettedException extends \RuntimeException
{
    public function __construct(
        string $message,
        private readonly int $status = 0,
        private readonly string $errorCode = '',
        private readonly array $body = [],
    ) {
        parent::__construct($message, $status);
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    public function getBody(): array
    {
        return $this->body;
    }
}
