<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Model;

/** A shared SociaMart coupon redeemed at the POS: SociaMart's answer, kept so checkout needs no API call. */
class SociamartCouponRedemption extends Model
{
    protected $fillable = [
        'tenant_id', 'user_id', 'redemption_id', 'attempt_id', 'code_hash',
        'discount_type', 'discount_value', 'max_amount', 'label', 'order_id',
    ];

    protected function casts(): array
    {
        return ['discount_value' => 'float', 'max_amount' => 'float'];
    }

    /** The discount on $base (the order after any manual discount): SociaMart's amount or percent, capped, never above the order. */
    public function discountFor(float $base): float
    {
        $discount = $this->discount_type === 'percent' ? round($base * $this->discount_value / 100, 2) : $this->discount_value;
        if ($this->max_amount !== null) {
            $discount = min($discount, $this->max_amount);
        }

        return round(max(0, min($discount, $base)), 2);
    }
}
