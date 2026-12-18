<?php

namespace App\Services\SociaMart;

use RuntimeException;

/** A shared coupon could not be applied. The message is safe to show the cashier; $unavailable means "API problem, sell without it". */
class CouponException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $unavailable = false)
    {
        parent::__construct($message);
    }
}
