<?php

namespace App\Models\Tenant;

use App\Jobs\PushSociaMartStock;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Inventory extends Model
{
    protected $table = 'inventory';

    protected $fillable = [
        'tenant_id',
        'product_id',
        'branch_id',
        'quantity_on_hand',
        'low_stock_threshold',
        'reorder_point',
        'reorder_quantity',
    ];

    protected static function booted(): void
    {
        // The one place every stock change passes (sales, refunds, adjustments, transfers, purchases, online orders).
        static::saved(function (Inventory $inventory) {
            if ($inventory->wasRecentlyCreated || $inventory->wasChanged('quantity_on_hand')) {
                // After commit: cache/queue writes inside a checkout transaction deadlock on PostgreSQL and abort the sale,
                // and a rolled-back count must never be pushed.
                DB::afterCommit(fn () => PushSociaMartStock::stockChanged($inventory));
            }
        });
    }

    protected function casts(): array
    {
        return [
            'quantity_on_hand' => 'integer',
            'low_stock_threshold' => 'integer',
            'reorder_point' => 'integer',
            'reorder_quantity' => 'integer',
        ];
    }

    public function scopeForTenant(Builder $query, Tenant $tenant): Builder
    {
        return $query->where('tenant_id', $tenant->id);
    }

    public function scopeLowStock(Builder $query): Builder
    {
        return $query->whereColumn('quantity_on_hand', '<=', 'low_stock_threshold')
            ->where('low_stock_threshold', '>', 0);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(InventoryAdjustment::class);
    }
}
