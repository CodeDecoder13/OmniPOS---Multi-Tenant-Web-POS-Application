<?php

namespace App\Services\SociaMart;

use App\Models\Tenant;
use App\Models\Tenant\SociamartCouponRedemption;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Redeems a shared SociaMart coupon once per checkout attempt. The attempt id is made by the server (kept in the cashier's
 * session); the redemption id sent to SociaMart is derived from it, so a double submit, a retry or two tabs always send the
 * same idempotency key and find the same stored answer. One shared code per sale. No code or customer data is logged or stored.
 */
class RedeemSociaMartCoupon
{
    private const REASONS = [
        'invalid_code' => 'That coupon code is not valid.',
        'not_found' => 'That coupon code is not valid.',
        'expired' => 'That coupon has expired.',
        'exhausted' => 'That coupon has already been used up.',
        'already_redeemed' => 'That coupon has already been used up.',
        'min_order_not_met' => 'The order is below the minimum for that coupon.',
        'not_applicable' => 'That coupon does not apply to this store.',
    ];

    public function __construct(private SociaMartApiClient $api) {}

    public static function enabled(Tenant $tenant): bool
    {
        return (bool) (config('sociamart.enabled') && config('sociamart.api_enabled') && $tenant->sociamartLink?->sync_enabled);
    }

    /**
     * @param  string|null  $attemptId  the cart's attempt id from the session; a used or missing one gets a fresh id (see the row)
     *
     * @throws CouponException
     */
    public function handle(Tenant $tenant, int $userId, string $code, float $subtotal, ?string $attemptId): SociamartCouponRedemption
    {
        if (! self::enabled($tenant)) {
            throw new CouponException('Shared coupons are not available for this store.', unavailable: true);
        }

        $code = trim($code);
        if (! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $code)) {
            throw new CouponException(self::REASONS['invalid_code']);
        }
        $hash = hash_hmac('sha256', $tenant->id.'|'.strtoupper($code), (string) config('app.key')); // keyed: short codes cannot be brute-forced from the hash

        // A sold cart, or one whose other code was dropped, moves to the next id. The next id is derived (not random), so a retry
        // after a timeout or 5xx, or a concurrent double submit, sends SociaMart the same idempotency key.
        $attemptId = $attemptId && Str::isUuid($attemptId) ? $attemptId : (string) Str::uuid();
        for ($i = 0; ($row = SociamartCouponRedemption::where('tenant_id', $tenant->id)->where('attempt_id', $attemptId)->first())
            && ($row->order_id || ! hash_equals($row->code_hash, $hash)); $i++) {
            if ($i >= 20) {
                throw new CouponException('Shared coupons are busy. Try again in a moment.', unavailable: true);
            }
            $attemptId = Uuid::uuid5(Uuid::NAMESPACE_URL, "sociamart-attempt:{$attemptId}:{$hash}")->toString();
        }

        try {
            $lock = Cache::lock("sociamart:coupon:{$tenant->id}:{$attemptId}", 30);
            $lock->block(10); // a double submit waits here, then finds the stored answer below
        } catch (Throwable) {
            throw new CouponException('Shared coupons are busy. Try again in a moment.', unavailable: true);
        }

        try {
            if ($row = SociamartCouponRedemption::where('tenant_id', $tenant->id)->where('attempt_id', $attemptId)->first()) {
                if ($row->order_id || ! hash_equals($row->code_hash, $hash)) { // changed by a concurrent request since the check above
                    throw new CouponException('Shared coupons are busy. Try again in a moment.', unavailable: true);
                }

                return $row;
            }

            return $this->redeem($tenant, $userId, $code, $hash, $subtotal, $attemptId);
        } finally {
            $lock->release();
        }
    }

    private function redeem(Tenant $tenant, int $userId, string $code, string $hash, float $subtotal, string $attemptId): SociamartCouponRedemption
    {
        $redemptionId = Uuid::uuid5(Uuid::NAMESPACE_URL, "sociamart-redemption:{$tenant->id}:{$attemptId}")->toString();

        try {
            $answer = $this->api->redeemCoupon($tenant->slug, $code, [
                'subtotal' => round($subtotal, 2), 'currency' => (string) ($tenant->data['currency'] ?? 'PHP'),
            ], $redemptionId);
        } catch (SociaMartApiException $e) {
            if ($e->status !== null && $e->status >= 400 && $e->status < 500 && $e->status !== 401 && $e->status !== 429) {
                throw new CouponException(self::REASONS[$e->reason ?? ''] ?? 'SociaMart did not accept that code.');
            }

            throw new CouponException('Shared coupons are unavailable right now. You can complete the sale without the code.', unavailable: true);
        }

        try {
            return SociamartCouponRedemption::create([
                'tenant_id' => $tenant->id, 'user_id' => $userId, 'redemption_id' => $redemptionId, 'attempt_id' => $attemptId, 'code_hash' => $hash,
                'discount_type' => $answer['type'], 'discount_value' => $answer['value'], 'max_amount' => $answer['max_amount'], 'label' => $answer['label'] ?: null,
            ]);
        } catch (UniqueConstraintViolationException) {
            return SociamartCouponRedemption::where('redemption_id', $redemptionId)->firstOrFail();
        }
    }
}
