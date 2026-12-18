<?php

namespace App\Services\Central;

use App\Enums\BusinessType;
use App\Models\Plan;
use App\Models\PromoCode;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\Tenant\CategoryService;
use App\Services\Tenant\PromotionService;
use App\Services\Tenant\RoleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RegisterService
{
    public function __construct(
        private RoleService $roleService,
        private CategoryService $categoryService,
        private PromotionService $promotionService,
    ) {}

    public function createTenantForUser(User $user, string $storeName, string $planSlug, BusinessType $businessType, ?string $promoCode = null, ?string $sociamartSellerId = null): Tenant
    {
        return DB::transaction(function () use ($user, $storeName, $planSlug, $businessType, $promoCode, $sociamartSellerId) {
            $slug = $this->generateUniqueSlug($storeName);
            $plan = Plan::where('slug', $planSlug)->firstOrFail();

            $tenant = Tenant::create([
                'id' => (string) Str::uuid(),
                'name' => $storeName,
                'slug' => $slug,
                'business_type' => $businessType,
                'owner_id' => $user->id,
                'sociamart_seller_id' => $sociamartSellerId,
            ]);

            $ownerRole = $this->roleService->createDefaultRoles($tenant);

            TenantUser::create([
                'user_id' => $user->id,
                'tenant_id' => $tenant->id,
                'role_id' => $ownerRole->id,
            ]);

            $promoCodeId = null;
            if ($promoCode) {
                // Lock the code so two sign-ups cannot both take the last use.
                $promo = PromoCode::where('code', strtoupper($promoCode))->lockForUpdate()->first();
                if ($promo && $promo->isValidForPlan($planSlug)) {
                    $promoCodeId = $promo->id;
                    $promo->incrementUsage();
                }
            }

            // A paid plan is only granted through a valid code. If the code ran out in the meantime,
            // fail (and roll everything back) instead of quietly creating a free paid tenant.
            // SociaMart stores are billed on SociaMart, so a priced plan (e.g. a legacy 3999 "enterprise") needs no code there.
            if (! $plan->isFree() && ! $promoCodeId && ! $sociamartSellerId) {
                throw ValidationException::withMessages([
                    'promo_code' => 'Invalid or expired promo code.',
                ]);
            }

            TenantSubscription::create([
                'tenant_id' => $tenant->id,
                'plan_id' => $plan->id,
                'promo_code_id' => $promoCodeId,
                'status' => 'active',
            ]);

            $this->categoryService->seedDefaults($tenant, $businessType);
            $this->promotionService->seedPresetDiscounts($tenant);

            return $tenant;
        });
    }

    private function generateUniqueSlug(string $name): string
    {
        // Cap below the 255-char column so a "-business" or "-N" suffix still fits.
        $slug = trim(Str::limit(Str::slug($name), 200, ''), '-');

        // These would collide with real routes (/admin/..., /login, ...), so a store named "Admin" becomes "admin-business".
        $reserved = ['admin', 'login', 'logout', 'register', 'receipts', 'auth', 'email', 'settings', 'up', 'dashboard', 'about', 'privacy', 'terms', 'features', 'pricing', 'how-it-works', 'two-factor-challenge', 'forgot-password', 'reset-password', 'verify-email', 'storage', 'build', 'api', 'setup'];
        if ($slug === '' || in_array($slug, $reserved, true)) {
            $slug = ($slug ?: 'store').'-business';
        }

        $original = $slug;
        $counter = 1;

        while (Tenant::where('slug', $slug)->exists()) {
            $slug = $original.'-'.$counter;
            $counter++;
        }

        return $slug;
    }
}
