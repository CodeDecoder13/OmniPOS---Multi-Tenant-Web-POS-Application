<?php

namespace App\Services\SociaMart;

use App\Jobs\SyncSociaMartProductsJob;
use App\Models\SociamartLink;
use App\Models\Tenant;
use App\Models\Tenant\Branch;
use InvalidArgumentException;

/**
 * Switches a store's SociaMart sync on or off and picks the branch that is sold online. Used by the
 * sociamart:link-store command and by the owner's settings page. The branch must belong to this store.
 */
class LinkSociaMartStore
{
    /**
     * @param  int|string|null  $branch  branch id or exact name; null keeps the current online branch
     *
     * @throws InvalidArgumentException with a message that is safe to show
     */
    public function handle(Tenant $tenant, int|string|null $branch, bool $enabled): SociamartLink
    {
        $link = SociamartLink::forTenant($tenant)->first();
        if (! $link) {
            if (! $tenant->sociamart_seller_id) {
                throw new InvalidArgumentException('This store has no SociaMart link.');
            }
            $link = new SociamartLink(['tenant_id' => $tenant->id, 'sociamart_seller_id' => $tenant->sociamart_seller_id]);
        }

        if ($branch !== null && $branch !== '') {
            $link->online_branch_id = $this->resolve($tenant, $branch)->id;
        }
        $link->sync_enabled = $enabled;
        $link->sync_explicitly_set = true; // an owner's or operator's choice: migrations and automatic enabling must leave it alone
        $link->sync_enabled_backup = $enabled; // keeps the choice if the flag column is rolled back and a migration runs again
        $link->save();

        if ($enabled) {
            SyncSociaMartProductsJob::dispatchFor($tenant);
        }

        return $link;
    }

    private function resolve(Tenant $tenant, int|string $branch): Branch
    {
        $query = Branch::where('tenant_id', $tenant->id);
        $found = is_int($branch) || ctype_digit((string) $branch)
            ? $query->whereKey((int) $branch)->get()
            : $query->whereRaw('lower(name) = ?', [mb_strtolower(trim((string) $branch))])->get();

        if ($found->count() !== 1) {
            throw new InvalidArgumentException($found->isEmpty() ? 'That branch does not belong to this store.' : 'More than one branch has that name; use its id.');
        }

        return $found->first();
    }
}
