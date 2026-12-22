<?php

namespace App\Models\Tenant;

use App\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Maps one SociaMart variant to one SociaMart POS product. */
class SociamartItemLink extends Model
{
    protected $fillable = [
        'tenant_id',
        'stock_imported_at',
        'sociamart_variant_id',
        'product_id',
        'sociamart_product_id',
        'variant_label',
        'variant_sku',
        'synced_name',
        'synced_price',
        'awaiting_stock',
    ];

    protected function casts(): array
    {
        return ['synced_price' => 'decimal:2', 'awaiting_stock' => 'boolean', 'stock_imported_at' => 'datetime'];
    }

    public function scopeForTenant(Builder $query, Tenant $tenant): Builder
    {
        return $query->where('tenant_id', $tenant->id);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
