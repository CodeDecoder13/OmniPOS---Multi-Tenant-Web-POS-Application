<?php

namespace App\Services\SociaMart;

use App\Enums\AdjustmentType;
use App\Models\SociamartLink;
use App\Models\Tenant;
use App\Models\Tenant\Branch;
use App\Models\Tenant\Category;
use App\Models\Tenant\Inventory;
use App\Models\Tenant\Product;
use App\Models\Tenant\SociamartItemLink;
use App\Services\PlanLimitService;
use App\Services\Tenant\InventoryService;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Imports one store's SociaMart catalog: one POS product per SociaMart variant, linked in sociamart_item_links.
 * Safe to run again and again. It never deletes, and never rewrites a product the store made or edited itself.
 * SociaMart's stock count is used once, to fill a product nobody has counted yet; after that the POS is the truth.
 */
class SyncSociaMartProducts
{
    private const MAX_PAGES = 100;

    public function __construct(private SociaMartApiClient $api, private InventoryService $inventory) {}

    /** True when the whole catalog was read and applied. */
    public function handle(Tenant $tenant): bool
    {
        $link = SociamartLink::forTenant($tenant)->first();
        if (! config('sociamart.api_enabled') || ! $link || ! $link->sync_enabled) {
            return false;
        }

        $lock = Cache::lock("sociamart:products:{$tenant->id}", 600); // one importer per store
        if (! $lock->get()) {
            return false;
        }

        try {
            $branchId = $this->onlineBranch($link);
            $variants = $this->fetch($tenant);
            $inCatalog = array_fill_keys(array_column($variants, 'id'), true);
            $skipped = 0;

            foreach ($variants as $variant) {
                try {
                    DB::transaction(fn () => $this->apply($tenant, $branchId, $variant, $inCatalog));
                } catch (DomainException|UniqueConstraintViolationException $e) {
                    $skipped++; // plan product limit or lapsed plan; or another store already holds this variant id
                }
            }

            SociaMartHealth::touch($tenant->id, 'last_product_sync_at');
            DB::table('sociamart_order_cursors')->where('tenant_id', $tenant->id)->update(['products_skipped' => $skipped]);
            if ($skipped) {
                Log::warning('SociaMart products not imported.', ['store' => $tenant->slug, 'count' => $skipped]);
            }

            return true;
        } catch (SociaMartApiException $e) {
            Log::warning('SociaMart product sync failed.', ['store' => $tenant->slug, 'status' => $e->status, 'error' => $e->getMessage()]);

            return false;
        } finally {
            $lock->release();
        }
    }

    /** A linked store with no branch chosen sells from its first active one. */
    private function onlineBranch(SociamartLink $link): ?int
    {
        if (! $link->online_branch_id) {
            $link->online_branch_id = Branch::where('tenant_id', $link->tenant_id)->where('is_active', true)->min('id');
            $link->save();
        }

        return $link->online_branch_id;
    }

    /**
     * The whole catalog first, so a failed page changes nothing and vanished variant ids can be told apart.
     *
     * @return list<array{id: string, product_id: string, name: string, label: string, sku: ?string, price: float, stock: ?int, active: bool, category: ?string}>
     */
    private function fetch(Tenant $tenant): array
    {
        $out = [];
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $answer = $this->api->catalog($tenant->slug, $page);
            if (! is_array($answer['products'] ?? null)) {
                throw new SociaMartApiException('SociaMart catalog answer had no product list.');
            }

            foreach ($answer['products'] as $product) {
                if (! is_array($product) || ! is_array($product['variants'] ?? null)) {
                    continue;
                }
                foreach ($product['variants'] as $v) {
                    $id = is_array($v) && is_scalar($v['variant_id'] ?? null) ? (string) $v['variant_id'] : '';
                    $name = is_string($product['name'] ?? null) ? trim($product['name']) : '';
                    $price = $v['price'] ?? null;
                    if (! preg_match('/^p?[0-9]{1,18}$/', $id) || $name === '' || ! is_numeric($price) || $price < 0 || $price > 99999999) {
                        continue;
                    }
                    $label = implode(' / ', array_filter(
                        is_array($v['attributes'] ?? null) ? $v['attributes'] : [],
                        fn ($a) => is_scalar($a) && (string) $a !== '',
                    ));
                    $sku = is_string($v['sku'] ?? null) ? trim($v['sku']) : '';
                    $stock = $v['stock'] ?? null;

                    $out[$id] = [
                        'id' => $id,
                        'product_id' => is_scalar($product['product_id'] ?? null) ? (string) $product['product_id'] : '',
                        'name' => Str::limit($label === '' ? $name : "{$name} ({$label})", 250, ''),
                        'label' => Str::limit($label, 250, ''),
                        'sku' => $sku === '' || mb_strlen($sku) > 255 ? null : $sku,
                        'price' => round((float) $price, 2),
                        'stock' => is_int($stock) && $stock >= 0 && $stock <= 1000000000 ? $stock : null,
                        'active' => ($product['active'] ?? true) !== false,
                        'category' => $this->categoryName($product['category'] ?? null),
                    ];
                }
            }

            if (! is_int($answer['next_page'] ?? null) || $answer['next_page'] <= $page) {
                return array_values($out);
            }
        }

        throw new SociaMartApiException('SociaMart catalog is larger than this sync reads.');
    }

    /** @param array<string,true> $inCatalog */
    private function apply(Tenant $tenant, ?int $branchId, array $v, array $inCatalog): void
    {
        $link = SociamartItemLink::forTenant($tenant)->where('sociamart_variant_id', $v['id'])->first()
            ?? $this->repoint($tenant, $v, $inCatalog)
            ?? $this->newLink($tenant, $branchId, $v);

        $product = Product::forTenant($tenant)->lockForUpdate()->find($link->product_id);
        if (! $product) {
            return;
        }

        // Follow SociaMart's name and price only while the product still shows what the last sync wrote.
        if ($link->synced_name !== null) {
            if ($product->name === $link->synced_name && $v['name'] !== $link->synced_name) {
                $product->name = $link->synced_name = $v['name'];
            }
            if ((float) $product->price === (float) $link->synced_price) {
                $product->price = $v['price'];
                $link->synced_price = $v['price'];
            }
            $product->save();
        }

        // Only a product this sync created, and only while the store has not picked a category itself.
        if ($link->synced_name !== null && $product->category_id === null && $v['category'] !== null) {
            $product->category_id = $this->categoryId($tenant, $v['category']);
            $product->save();
        }

        $link->fill(['sociamart_product_id' => $v['product_id'], 'variant_label' => $v['label'], 'variant_sku' => $v['sku']])->save();

        if ($branchId && $link->synced_name !== null && $product->tracksStock()) {
            $this->seed($tenant, $link, $product, $branchId, $v['stock']);
        }
    }

    /** SociaMart recreates variant ids when a product is edited: move the old link over instead of importing a twin. */
    private function repoint(Tenant $tenant, array $v, array $inCatalog): ?SociamartItemLink
    {
        $stale = SociamartItemLink::forTenant($tenant)->with('product')->get()
            ->reject(fn ($l) => isset($inCatalog[$l->sociamart_variant_id]));

        $link = $stale->first(fn ($l) => $v['product_id'] !== '' && $l->sociamart_product_id === $v['product_id'] && $l->variant_label === $v['label'])
            ?? ($v['sku'] !== null ? $stale->first(fn ($l) => $l->variant_sku === $v['sku'] || $l->product?->sku === $v['sku']) : null);

        $link?->fill(['sociamart_variant_id' => $v['id']])->save();

        return $link;
    }

    private function newLink(Tenant $tenant, ?int $branchId, array $v): SociamartItemLink
    {
        $own = $v['sku'] !== null ? Product::forTenant($tenant)->where('sku', $v['sku'])->first() : null;

        // The store already sells this SKU: link it and leave it exactly as it is.
        if ($own && $own->tracksStock() && ! SociamartItemLink::where('product_id', $own->id)->exists()) {
            $counted = $branchId && Inventory::where('product_id', $own->id)->where('branch_id', $branchId)->where('quantity_on_hand', '>', 0)->exists();

            return SociamartItemLink::create([
                'tenant_id' => $tenant->id, 'sociamart_variant_id' => $v['id'], 'product_id' => $own->id, 'awaiting_stock' => ! $counted,
            ]);
        }

        PlanLimitService::ensureWithinLimit($tenant, 'products');

        $slug = Str::limit(Str::slug($v['name']) ?: 'product', 200, '').'-sm'.$v['id'];
        if (Product::forTenant($tenant)->where('slug', $slug)->exists()) {
            $slug .= '-'.Str::lower(Str::random(6));
        }
        $product = Product::create([
            'tenant_id' => $tenant->id, 'name' => $v['name'], 'slug' => $slug, 'sku' => $own ? null : $v['sku'],
            'price' => $v['price'], 'category_id' => $v['category'] !== null ? $this->categoryId($tenant, $v['category']) : null,
            'is_active' => $v['active'], 'created_by' => $tenant->owner_id,
        ]);

        return SociamartItemLink::create([
            'tenant_id' => $tenant->id, 'sociamart_variant_id' => $v['id'], 'product_id' => $product->id,
            'synced_name' => $v['name'], 'synced_price' => $v['price'], 'awaiting_stock' => true,
        ]);
    }

    /** SociaMart sends a category as a name or as {id, name}. */
    private function categoryName(mixed $raw): ?string
    {
        $name = is_array($raw) ? ($raw['name'] ?? null) : $raw;
        $name = is_string($name) ? trim($name) : '';

        return $name === '' ? null : Str::limit($name, 100, '');
    }

    /** The store's category with this name (any case); created when it does not exist yet. */
    private function categoryId(Tenant $tenant, string $name): int
    {
        $existing = Category::forTenant($tenant)->whereRaw('lower(name) = ?', [Str::lower($name)])->first();
        if ($existing) {
            return $existing->id;
        }

        $slug = Str::slug($name) ?: 'category';
        if (Category::forTenant($tenant)->where('slug', $slug)->exists()) {
            $slug .= '-'.Str::lower(Str::random(5));
        }

        return Category::create(['tenant_id' => $tenant->id, 'name' => $name, 'slug' => $slug, 'is_active' => true])->id;
    }

    /** Gives an imported product its stock row, and SociaMart's count once while nobody has counted it here. */
    private function seed(Tenant $tenant, SociamartItemLink $link, Product $product, int $branchId, ?int $stock): void
    {
        $row = Inventory::firstOrCreate(
            ['product_id' => $product->id, 'branch_id' => $branchId],
            ['tenant_id' => $tenant->id, 'quantity_on_hand' => 0, 'low_stock_threshold' => 0],
        );

        if (! $link->awaiting_stock || $stock === null || $row->quantity_on_hand !== 0) {
            return;
        }

        $link->update(['awaiting_stock' => false, 'stock_imported_at' => now()]); // sales before this moment are already inside the count
        if ($stock > 0) {
            $this->inventory->adjust($row, AdjustmentType::Initial, $stock, 'Stock imported from SociaMart', $tenant->owner_id);
        }
    }
}
