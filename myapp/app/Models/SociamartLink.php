<?php

namespace App\Models;

use App\Models\Tenant\Branch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Links one SociaMart seller to one SociaMart POS store and the branch sold online. */
class SociamartLink extends Model
{
    protected $fillable = [
        'tenant_id',
        'sociamart_seller_id',
        'online_branch_id',
        'sync_enabled',
        'sync_explicitly_set',
    ];

    protected function casts(): array
    {
        return ['sync_enabled' => 'boolean', 'sync_explicitly_set' => 'boolean', 'sync_enabled_backup' => 'boolean'];
    }

    public function scopeForTenant(Builder $query, Tenant $tenant): Builder
    {
        return $query->where('tenant_id', $tenant->id);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function onlineBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'online_branch_id');
    }
}
