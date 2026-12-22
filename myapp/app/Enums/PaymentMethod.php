<?php

namespace App\Enums;

enum PaymentMethod: string
{
    case Cash = 'cash';
    case Card = 'card';
    case EWallet = 'e_wallet';
    case BankTransfer = 'bank_transfer';
    case Other = 'other';
    case Online = 'online';
    // Online-order methods. They come from SociaMart and are never offered at the till.
    case Cod = 'cod';
    case Gcash = 'gcash';
    case Maya = 'maya';
    case SocialPay = 'socialpay';

    public function label(): string
    {
        return match ($this) {
            self::Cash => 'Cash',
            self::Card => 'Card',
            self::EWallet => 'E-Wallet',
            self::BankTransfer => 'Bank Transfer',
            self::Other => 'Other',
            self::Online => 'Online',
            self::Cod => 'Cash on Delivery',
            self::Gcash => 'GCash',
            self::Maya => 'Maya',
            self::SocialPay => 'SocialPay',
        };
    }

    /** The methods a cashier can take at the till. */
    public static function tillMethods(): array
    {
        return [self::Cash, self::Card, self::EWallet, self::BankTransfer, self::Other, self::Online];
    }

    /** Reads SociaMart's payment_method; null when it is missing, so nothing is guessed. */
    public static function fromFeed(mixed $value): ?self
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return match (strtolower(trim($value))) {
            'cod', 'cash_on_delivery' => self::Cod,
            'gcash' => self::Gcash,
            'maya', 'paymaya' => self::Maya,
            'socialpay' => self::SocialPay,
            'card', 'credit_card', 'debit_card' => self::Card,
            'bank_transfer', 'bank' => self::BankTransfer,
            'online_payment', 'online' => self::Online,
            'cash' => self::Cash,
            default => self::Other,
        };
    }
}
