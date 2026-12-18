<?php

namespace App\Services\Central;

use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;

/**
 * Applies the SociaMart POS role to the user's existing membership in that seller's store, on every sign-in.
 * Rules: never joins a store (the owner must have added the user); a role SociaMart no longer reports
 * deactivates the membership; the store's owner_id user is never changed, so the sole owner cannot be locked out.
 */
class SyncSociaMartRole
{
    /** SociaMart pos_role (lowercase) => system role slug. */
    public const ROLE_MAP = ['main' => 'owner', 'owner' => 'owner', 'manager' => 'admin', 'cashier' => 'cashier'];

    /** Higher number = more access. Roles not listed here (custom roles) are never moved by a downgrade-only call. */
    private const RANK = ['cashier' => 1, 'admin' => 2, 'owner' => 3];

    /** @param bool $downgradeOnly apply only what can never give more access: a removal, or a move to a lower role (sign-in payload while the API is failing) */
    public function handle(User $user, string $sellerKey, ?string $posRole, bool $downgradeOnly = false): void
    {
        $tenant = Tenant::where('sociamart_seller_id', $sellerKey)->first();
        if (! $tenant || $tenant->owner_id === $user->id) {
            return;
        }

        $membership = TenantUser::where('tenant_id', $tenant->id)->where('user_id', $user->id)->first();
        if (! $membership) {
            return;
        }

        $slug = self::ROLE_MAP[$posRole] ?? null;
        $role = $slug ? Role::where('tenant_id', $tenant->id)->where('is_system', true)->where('slug', $slug)->first() : null;

        if ($downgradeOnly && $role) {
            $current = self::RANK[$membership->role?->slug ?? ''] ?? null;
            if ($current === null || (self::RANK[$role->slug] ?? 0) >= $current) {
                return;
            }
        }

        // An unknown role never reactivates a membership; a known one keeps the owner's own is_active choice.
        $membership->update($role ? ['role_id' => $role->id] : ['is_active' => false]);
    }
}
