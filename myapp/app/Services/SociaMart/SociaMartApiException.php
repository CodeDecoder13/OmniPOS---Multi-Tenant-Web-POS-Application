<?php

namespace App\Services\SociaMart;

use RuntimeException;

/**
 * The only exception the client throws. The message is built by us and never contains a header, token,
 * secret or body, and the original exception is deliberately not chained (its trace and message can).
 */
class SociaMartApiException extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $status = null, public readonly bool $sellerMismatch = false, public readonly ?string $reason = null)
    {
        parent::__construct($message);
    }

    /** True for network failures and 5xx: worth trying again later. */
    public function isTransient(): bool
    {
        return $this->status === null || $this->status >= 500;
    }
}
