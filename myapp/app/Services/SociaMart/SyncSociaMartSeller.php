<?php

namespace App\Services\SociaMart;

use App\Models\Tenant;
use App\Models\TenantUser;
use App\Services\Central\SyncPlanFromSociaMart;
use App\Services\Central\SyncSociaMartRole;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Pulls one store's plan, status and POS staff from SociaMart and applies them with the existing
 * SyncPlanFromSociaMart and SyncSociaMartRole. SociaMart is the source of truth.
 * On any API failure nothing changes: the last known plan and roles stay, so a failure can never grant more.
 */
class SyncSociaMartSeller
{
    public function __construct(private SociaMartApiClient $api, private SyncPlanFromSociaMart $plans, private SyncSociaMartRole $roles) {}

    /** True when the store was synced; false when the API is off, the link is off, or SociaMart could not be read. */
    public function handle(Tenant $tenant, ?SociaMartApiClient $api = null): bool
    {
        $api ??= $this->api; // sign-in passes a copy with a short time budget
        $link = $tenant->sociamartLink;
        if (! config('sociamart.api_enabled') || ! $link || ! $link->sync_enabled) {
            return false;
        }

        try {
            $plan = $api->sellerPlan($tenant->slug);
            $staff = $api->sellerStaff($tenant->slug);
        } catch (SociaMartApiException $e) {
            Log::warning('SociaMart sync failed; keeping the last known plan and roles.', ['store' => $tenant->slug, 'status' => $e->status]);

            return false;
        }

        if (! is_array($staff['staff'] ?? null)) { // an answer without the list is not "nobody": never deactivate on it
            Log::warning('SociaMart staff answer had no list; nothing changed.', ['store' => $tenant->slug]);

            return false;
        }

        try {
            $this->plans->handle($tenant, $plan['plan'] ?? null, $plan['plan_status'] ?? null);
        } catch (InvalidArgumentException $e) {
            Log::warning('SociaMart plan not applied.', ['store' => $tenant->slug, 'reason' => $e->getMessage()]);
        }

        $this->applyStaff($tenant, $staff['staff']);
        SociaMartHealth::touch($tenant->id, 'last_plan_sync_at');

        return true;
    }

    /** @param list<array{user_id: mixed, pos_role?: mixed}> $staff */
    private function applyStaff(Tenant $tenant, array $staff): void
    {
        $roleOf = [];
        foreach ($staff as $member) {
            if (is_array($member) && isset($member['user_id'])) {
                $roleOf[(string) $member['user_id']] = is_string($member['pos_role'] ?? null) ? strtolower(trim($member['pos_role'])) : null;
            }
        }

        // Only people SociaMart knows (sociamart_user_id) are judged; the owner_id user and non-members are skipped inside SyncSociaMartRole.
        $members = TenantUser::with('user')->where('tenant_id', $tenant->id)->get();
        foreach ($members as $membership) {
            $user = $membership->user;
            if ($user?->sociamart_user_id) {
                $this->roles->handle($user, (string) $tenant->sociamart_seller_id, $roleOf[(string) $user->sociamart_user_id] ?? null);
            }
        }
    }
}
