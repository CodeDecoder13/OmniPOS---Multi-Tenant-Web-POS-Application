<?php

namespace App\Enums;

enum PaymentStatus: string
{
    case Pending = 'pending';
    case Completed = 'completed';
    case Failed = 'failed';
    case Refunded = 'refunded';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::Completed => 'Completed',
            self::Failed => 'Failed',
            self::Refunded => 'Refunded',
        };
    }

    /** Reads SociaMart's payment_status; null when it is missing or unknown, so an unpaid order is never marked paid. */
    public static function fromFeed(mixed $value): ?self
    {
        if (! is_string($value)) {
            return null;
        }

        return match (strtolower(trim($value))) {
            'pending', 'unpaid', 'awaiting_payment', 'pending_payment' => self::Pending,
            'paid', 'completed', 'succeeded' => self::Completed,
            'failed', 'expired' => self::Failed,
            'refunded' => self::Refunded,
            default => null,
        };
    }
}
