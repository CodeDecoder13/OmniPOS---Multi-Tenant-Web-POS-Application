<?php

namespace App\Services\Central;

use App\Enums\SubscriptionStatus;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use InvalidArgumentException;

/**
 * Sets a store's plan (and, when SociaMart says so, its subscription status) from SociaMart.
 * Nothing is deleted: a lapsed or smaller plan only blocks new branches, users and products (PlanLimitService).
 */
class SyncPlanFromSociaMart
{
    /** SociaMart plan_status => subscription status. Anything else is rejected. */
    private const STATUSES = [
        'active' => SubscriptionStatus::Active,
        'past_due' => SubscriptionStatus::PastDue,
        'expired' => SubscriptionStatus::Expired,
        'cancelled' => SubscriptionStatus::Cancelled,
    ];

    /**
     * @throws InvalidArgumentException when the tier or status is unknown; nothing is changed then.
     */
    public function handle(Tenant $tenant, ?string $tier, ?string $status = null, bool $downgradeOnly = false): void
    {
        $plan = null;
        if ($tier !== null && $tier !== '') {
            $slug = config('sociamart.plan_map.'.strtolower(trim($tier)));
            $plan = $slug ? Plan::active()->where('slug', $slug)->first() : null;
            if (! $plan) {
                throw new InvalidArgumentException("Unknown SociaMart plan [{$tier}].");
            }
        }

        $newStatus = null;
        if ($status !== null && $status !== '') {
            $newStatus = self::STATUSES[strtolower(trim($status))] ?? throw new InvalidArgumentException("Unknown plan status [{$status}].");
        }

        if ($downgradeOnly) { // never give more than the store has now: only a lower tier or a worse status goes through
            $tiers = array_values(array_unique(array_values(config('sociamart.plan_map'))));
            $now = $tenant->subscription?->plan?->slug;
            if ($plan && (! in_array($now, $tiers, true) || array_search($plan->slug, $tiers, true) >= array_search($now, $tiers, true))) {
                $plan = null;
            }
            $badness = [SubscriptionStatus::Active->value => 0, SubscriptionStatus::PastDue->value => 1, SubscriptionStatus::Expired->value => 2, SubscriptionStatus::Cancelled->value => 2];
            if ($newStatus && ($badness[$newStatus->value] ?? 0) <= ($badness[$tenant->subscription?->status?->value] ?? 0)) {
                $newStatus = null;
            }
        }

        if (! $plan && ! $newStatus) {
            return;
        }

        $sub = $tenant->subscription ?? new TenantSubscription(['tenant_id' => $tenant->id, 'status' => SubscriptionStatus::Active]);
        if (! $sub->exists && ! $plan) {
            throw new InvalidArgumentException('The store has no plan to change the status of.');
        }

        // The promo code only ever granted a paid plan; SociaMart now decides the plan.
        $sub->fill(array_filter(['plan_id' => $plan?->id, 'status' => $newStatus], fn ($v) => $v !== null));
        if ($plan) {
            $sub->promo_code_id = null;
        }
        $sub->save();
    }
}
