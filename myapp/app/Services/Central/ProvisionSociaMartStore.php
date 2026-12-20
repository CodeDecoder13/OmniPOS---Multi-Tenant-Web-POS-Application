<?php

namespace App\Services\Central;

use App\Enums\BusinessType;
use App\Models\Plan;
use App\Models\SociamartLink;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * First sign-in of a SociaMart main account creates its store. Reuses RegisterService, so the tenant, the four
 * system roles, owner membership, subscription, default categories and ID discount presets match a normal sign-up.
 */
class ProvisionSociaMartStore
{
    /** SociaMart pos_role values (lowercased) allowed to create a store. Assumption: absent/unknown means no. */
    public const MAIN_ROLES = ['main', 'owner'];

    public function __construct(private RegisterService $register) {}

    public function canCreateStore(?string $posRole): bool
    {
        return in_array($posRole, self::MAIN_ROLES, true);
    }

    /** Returns the seller's store: the existing one if there is already one (idempotent), else a new one. */
    public function handle(User $owner, string $sellerId, string $storeName, ?string $planTier = null): Tenant
    {
        $storeName = Str::limit($storeName, 255, ''); // the name comes from SociaMart and tenants.name is varchar(255)

        for ($attempt = 0; $attempt < 3; $attempt++) {
            if ($tenant = Tenant::where('sociamart_seller_id', $sellerId)->first()) {
                return $tenant;
            }

            try {
                return DB::transaction(function () use ($owner, $sellerId, $storeName, $planTier) {
                    $tenant = $this->register->createTenantForUser(
                        $owner, $storeName, $this->planSlug($planTier), BusinessType::Other, null, $sellerId,
                    );
                    // Sync is on from the start; the online branch is picked once the store has one.
                    SociamartLink::create(['tenant_id' => $tenant->id, 'sociamart_seller_id' => $sellerId, 'sync_enabled' => true]);

                    return $tenant;
                });
            } catch (UniqueConstraintViolationException $e) {
                // A concurrent first sign-in won (same seller) or took our slug; loop to pick up the winner or retry the slug.
            }
        }

        throw $e;
    }

    private function planSlug(?string $tier): string
    {
        $slug = $tier ? config("sociamart.plan_map.{$tier}") : null;

        if ($slug && Plan::active()->where('slug', $slug)->exists()) {
            return $slug;
        }

        // Fallback until the SociaMart plans exist: the cheapest, smallest active plan.
        return Plan::active()->orderBy('price')->orderBy('max_products')->orderBy('id')->firstOrFail()->slug;
    }
}
