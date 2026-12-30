<?php

declare(strict_types=1);

namespace Mailvetted\Exception;

/** 429: too many requests; getRetryAfter() is the number of seconds to wait. */
class RateLimitException extends MailvettedException
{
    private int $retryAfter = 0;

    public function withRetryAfter(int $seconds): self
    {
        $this->retryAfter = $seconds;
        return $this;
    }

    public function getRetryAfter(): int
    {
        return $this->retryAfter;
    }
}
