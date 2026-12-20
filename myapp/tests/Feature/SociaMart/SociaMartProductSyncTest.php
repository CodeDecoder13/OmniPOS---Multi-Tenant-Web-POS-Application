<?php

namespace Tests\Feature\SociaMart;

use App\Jobs\PushSociaMartStock;
use App\Jobs\SyncSociaMartProductsJob;
use App\Models\Plan;
use App\Models\SociamartLink;
use App\Models\Tenant;
use App\Models\Tenant\Branch;
use App\Models\Tenant\Category;
use App\Models\Tenant\Inventory;
use App\Models\Tenant\Product;
use App\Models\Tenant\SociamartItemLink;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Services\SociaMart\LinkSociaMartStore;
use App\Services\SociaMart\SyncSociaMartProducts;
use App\Services\Tenant\SociaMartStockService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

class SociaMartProductSyncTest extends SociaMartApiTestCase
{
    /** @var list<array> the catalog SociaMart currently answers with */
    private array $catalog = [];

    private int $pageSize = 200;

    private bool $down = false;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::fake(function (Request $r) {
            if (str_contains($r->url(), '/oauth/token')) {
                return $this->token();
            }
            if ($this->down || ! preg_match('#/sellers/([a-z0-9-]+)/catalog#', $r->url(), $m)) {
                return Http::response(['error' => 'server_error'], 500);
            }
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
            $page = (int) ($q['page'] ?? 1);

            return Http::response([
                'store_slug' => $m[1], 'seller_id' => 'seller-'.$m[1],
                'products' => array_slice($this->catalog, ($page - 1) * $this->pageSize, $this->pageSize),
                'next_page' => $page * $this->pageSize < count($this->catalog) ? $page + 1 : null,
            ]);
        });
    }

    private function item(string $productId, string $name, array $variants): array
    {
        return ['product_id' => $productId, 'name' => $name, 'sku' => null, 'variants' => $variants];
    }

    private function variant(string $id, float $price = 100, ?string $sku = null, array $attributes = [], ?int $stock = null): array
    {
        return ['variant_id' => $id, 'sku' => $sku, 'attributes' => $attributes, 'price' => $price]
            + ($stock === null ? [] : ['stock' => $stock]);
    }

    private function linkedStore(string $slug = 'lego'): array
    {
        $tenant = Tenant::create(['id' => fake()->uuid(), 'name' => $slug, 'slug' => $slug, 'business_type' => 'retail', 'owner_id' => User::factory()->create()->id, 'sociamart_seller_id' => 'seller-'.$slug]);
        $online = Branch::create(['tenant_id' => $tenant->id, 'name' => 'Main', 'code' => 'MAIN']);
        SociamartLink::create(['tenant_id' => $tenant->id, 'sociamart_seller_id' => 'seller-'.$slug, 'sync_enabled' => true]);

        return [$tenant, $online];
    }

    private function sync(Tenant $tenant): bool
    {
        return app(SyncSociaMartProducts::class)->handle($tenant->fresh());
    }

    private function linked(string $variant): ?Product
    {
        return SociamartItemLink::where('sociamart_variant_id', $variant)->first()?->product;
    }

    private function levels(Tenant $tenant, Branch $branch): array
    {
        return array_column(app(SociaMartStockService::class)->levels($tenant, $branch->id), 'quantity', 'variant_id');
    }

    public function test_it_imports_every_page_one_product_per_variant_and_running_again_adds_nothing(): void
    {
        [$tenant, $online] = $this->linkedStore();
        $this->pageSize = 1;
        $this->catalog = [
            $this->item('1', 'Castle', [$this->variant('p1', 250.5, 'CAS', stock: 7)]),
            $this->item('2', 'Brick', [$this->variant('21', 5, attributes: ['color' => 'Red']), $this->variant('22', 6, attributes: ['color' => 'Blue'])]),
        ];

        $this->assertTrue($this->sync($tenant));
        $this->assertTrue($this->sync($tenant));

        $this->assertSame(['Brick (Blue)', 'Brick (Red)', 'Castle'], Product::where('tenant_id', $tenant->id)->orderBy('name')->pluck('name')->all());
        $this->assertSame(3, SociamartItemLink::where('tenant_id', $tenant->id)->count());
        $this->assertSame('250.50', $this->linked('p1')->price);
        $this->assertSame(7, $this->on($this->linked('p1'), $online));
        $this->assertSame($online->id, SociamartLink::forTenant($tenant)->value('online_branch_id'));
        // Unknown stock is never pushed as 0.
        $this->assertSame(['p1' => 7], $this->levels($tenant, $online));
    }

    public function test_products_get_their_sociamart_category_and_a_stores_own_choice_is_kept(): void
    {
        [$tenant] = $this->linkedStore();
        Category::create(['tenant_id' => $tenant->id, 'name' => 'Toys', 'slug' => 'toys', 'is_active' => true]);
        $this->catalog = [
            $this->item('1', 'Castle', [$this->variant('p1')]) + ['category' => ['category_id' => 5, 'name' => 'toys', 'slug' => 'toys', 'parent_id' => null]],
            $this->item('2', 'Brick', [$this->variant('p2')]) + ['category' => 'Building'],
            $this->item('3', 'Plain', [$this->variant('p3')]),
        ];

        $this->sync($tenant);

        $this->assertSame(2, Category::where('tenant_id', $tenant->id)->count());
        $this->assertSame('Toys', $this->linked('p1')->category->name);
        $this->assertSame('Building', $this->linked('p2')->category->name);
        $this->assertNull($this->linked('p3')->category_id);

        // The store moves a product to its own category; a later sync leaves it there.
        $mine = Category::create(['tenant_id' => $tenant->id, 'name' => 'Mine', 'slug' => 'mine', 'is_active' => true]);
        $this->linked('p2')->update(['category_id' => $mine->id]);
        $this->sync($tenant);
        $this->assertSame($mine->id, $this->linked('p2')->category_id);
        $this->assertSame(3, Category::where('tenant_id', $tenant->id)->count());
    }

    public function test_stock_is_seeded_when_sociamart_starts_sending_it_and_never_again(): void
    {
        [$tenant, $online] = $this->linkedStore();
        $this->catalog = [$this->item('1', 'Castle', [$this->variant('p1')])];
        $this->sync($tenant);
        $this->assertSame([], $this->levels($tenant, $online));

        $this->catalog = [$this->item('1', 'Castle', [$this->variant('p1', stock: 4)])];
        $this->sync($tenant);
        $this->assertSame(4, $this->on($this->linked('p1'), $online));

        Inventory::where('product_id', $this->linked('p1')->id)->first()->update(['quantity_on_hand' => 2]);
        $this->sync($tenant);
        $this->assertSame(2, $this->on($this->linked('p1'), $online));
    }

    public function test_once_counted_a_sold_out_product_is_pushed_as_zero(): void
    {
        [$tenant, $online] = $this->linkedStore();
        $this->catalog = [$this->item('1', 'Castle', [$this->variant('p1')])];
        $this->sync($tenant);

        $row = Inventory::where('product_id', $this->linked('p1')->id)->first();
        $row->update(['quantity_on_hand' => 3]);
        PushSociaMartStock::stockChanged($row);
        $row->update(['quantity_on_hand' => 0]);

        $this->assertSame(['p1' => 0], $this->levels($tenant, $online));
    }

    public function test_a_stores_own_product_is_linked_by_sku_but_never_changed(): void
    {
        [$tenant, $online] = $this->linkedStore();
        $own = Product::create(['tenant_id' => $tenant->id, 'name' => 'My castle', 'slug' => 'my-castle', 'sku' => 'CAS', 'price' => 99]);
        $this->catalog = [$this->item('1', 'Castle', [$this->variant('p1', 250, 'CAS', stock: 9)])];

        $this->sync($tenant);

        $this->assertSame(1, Product::where('tenant_id', $tenant->id)->count());
        $this->assertSame($own->id, $this->linked('p1')->id);
        $this->assertSame(['My castle', '99.00'], [$own->fresh()->name, $own->fresh()->price]);
        $this->assertSame([], $this->levels($tenant, $online)); // not counted yet: nothing pushed
    }

    public function test_name_and_price_follow_sociamart_until_the_store_edits_them(): void
    {
        [$tenant] = $this->linkedStore();
        $this->catalog = [$this->item('1', 'Castle', [$this->variant('p1', 100)])];
        $this->sync($tenant);

        $this->catalog = [$this->item('1', 'Big Castle', [$this->variant('p1', 120)])];
        $this->sync($tenant);
        $this->assertSame(['Big Castle', '120.00'], [$this->linked('p1')->name, $this->linked('p1')->price]);

        $this->linked('p1')->update(['price' => 90, 'name' => 'Shop castle']);
        $this->catalog = [$this->item('1', 'Huge Castle', [$this->variant('p1', 200)])];
        $this->sync($tenant);
        $this->assertSame(['Shop castle', '90.00'], [$this->linked('p1')->name, $this->linked('p1')->price]);
    }

    public function test_recreated_variant_ids_move_the_link_instead_of_duplicating(): void
    {
        [$tenant] = $this->linkedStore();
        $this->catalog = [$this->item('2', 'Brick', [$this->variant('21', attributes: ['color' => 'Red'])])];
        $this->sync($tenant);
        $id = $this->linked('21')->id;

        $this->catalog = [$this->item('2', 'Brick', [$this->variant('31', attributes: ['color' => 'Red'])])];
        $this->sync($tenant);

        $this->assertSame($id, $this->linked('31')->id);
        $this->assertNull($this->linked('21'));
        $this->assertSame(1, Product::where('tenant_id', $tenant->id)->count());
    }

    public function test_it_stays_inside_the_plan_limit(): void
    {
        [$tenant] = $this->linkedStore();
        $plan = Plan::create(['name' => 'Tiny', 'slug' => 'tiny', 'price' => 0, 'max_branches' => 1, 'max_users' => 1, 'max_products' => 1, 'features' => []]);
        TenantSubscription::create(['tenant_id' => $tenant->id, 'plan_id' => $plan->id, 'status' => 'active', 'starts_at' => now()]);
        $this->catalog = [$this->item('1', 'A', [$this->variant('p1')]), $this->item('2', 'B', [$this->variant('p2')])];

        $this->assertTrue($this->sync($tenant));

        $this->assertSame(1, Product::where('tenant_id', $tenant->id)->count());
        $this->assertDatabaseHas('sociamart_order_cursors', ['tenant_id' => $tenant->id, 'products_skipped' => 1]);
    }

    public function test_one_store_can_never_take_over_another_stores_link(): void
    {
        [$first] = $this->linkedStore('first');
        [$second] = $this->linkedStore('second');
        $this->catalog = [$this->item('1', 'Castle', [$this->variant('p1')])];
        $this->sync($first);
        $this->sync($second);

        $this->assertSame($first->id, $this->linked('p1')->tenant_id);
        $this->assertSame(0, Product::where('tenant_id', $second->id)->count()); // rolled back with the refused link
    }

    public function test_a_failed_read_or_a_switched_off_link_changes_nothing(): void
    {
        [$tenant] = $this->linkedStore();
        $this->catalog = [$this->item('1', 'Castle', [$this->variant('p1')])];

        $this->down = true;
        $this->assertFalse($this->sync($tenant));
        $this->down = false;
        SociamartLink::forTenant($tenant)->update(['sync_enabled' => false]);
        $this->assertFalse($this->sync($tenant));

        $this->assertSame(0, Product::count());
    }

    public function test_the_command_and_saving_settings_start_the_import(): void
    {
        [$tenant, $online] = $this->linkedStore();
        $this->catalog = [$this->item('1', 'Castle', [$this->variant('p1')])];

        app(LinkSociaMartStore::class)->handle($tenant, $online->id, true);
        Queue::assertPushed(SyncSociaMartProductsJob::class);

        $this->artisan('sociamart:sync-products')->assertSuccessful();
        $this->assertSame(1, Product::where('tenant_id', $tenant->id)->count());
    }
}
