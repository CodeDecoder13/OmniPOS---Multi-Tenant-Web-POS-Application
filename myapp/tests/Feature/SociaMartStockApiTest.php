<?php

namespace Tests\Feature;

use App\Enums\AdjustmentType;
use App\Events\LowStockReached;
use App\Models\SociamartLink;
use App\Models\Tenant;
use App\Models\Tenant\Branch;
use App\Models\Tenant\Inventory;
use App\Models\Tenant\InventoryAdjustment;
use App\Models\Tenant\Product;
use App\Models\Tenant\SociamartItemLink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class SociaMartStockApiTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'svc_test_token';

    protected function setUp(): void
    {
        parent::setUp();
        config(['sociamart.enabled' => true, 'sociamart.service_token' => self::TOKEN]);
    }

    /** A linked store with one online branch and a goods product "v1" holding $stock units. */
    private function store(string $slug, int $stock = 10, string $variant = 'v1'): array
    {
        $tenant = Tenant::create(['id' => fake()->uuid(), 'name' => $slug, 'slug' => $slug, 'business_type' => 'retail', 'owner_id' => User::factory()->create()->id, 'sociamart_seller_id' => 'seller-'.$slug]);
        $online = Branch::create(['tenant_id' => $tenant->id, 'name' => 'Online', 'code' => 'ON']);
        $shop = Branch::create(['tenant_id' => $tenant->id, 'name' => 'Shop', 'code' => 'SH']);
        SociamartLink::create(['tenant_id' => $tenant->id, 'sociamart_seller_id' => 'seller-'.$slug, 'online_branch_id' => $online->id, 'sync_enabled' => true]);
        $product = $this->product($tenant, $variant, $online, $stock);
        Inventory::create(['tenant_id' => $tenant->id, 'product_id' => $product->id, 'branch_id' => $shop->id, 'quantity_on_hand' => 50, 'low_stock_threshold' => 0]);

        return [$tenant, $online, $shop, $product];
    }

    private function product(Tenant $tenant, string $variant, Branch $branch, int $stock, array $attrs = []): Product
    {
        $product = Product::create($attrs + ['tenant_id' => $tenant->id, 'name' => 'P '.$variant, 'slug' => 'p-'.$variant.'-'.$tenant->slug, 'price' => 10]);
        SociamartItemLink::create(['tenant_id' => $tenant->id, 'sociamart_variant_id' => $variant, 'product_id' => $product->id]);
        Inventory::create(['tenant_id' => $tenant->id, 'product_id' => $product->id, 'branch_id' => $branch->id, 'quantity_on_hand' => $stock, 'low_stock_threshold' => 0]);

        return $product;
    }

    private function on(Product $p, Branch $b): int
    {
        return Inventory::where('product_id', $p->id)->where('branch_id', $b->id)->value('quantity_on_hand');
    }

    private function deduct(string $slug, string $order, array $items, ?string $token = self::TOKEN)
    {
        return $this->withToken($token ?? '')->postJson("/api/v1/stores/{$slug}/stock/deductions", ['order_number' => $order, 'items' => $items]);
    }

    private function restock(string $slug, array $body, string $token = self::TOKEN)
    {
        return $this->withToken($token)->postJson("/api/v1/stores/{$slug}/stock/restocks", $body);
    }

    private function line(string $variant, int $q): array
    {
        return ['variant_id' => $variant, 'quantity' => $q];
    }

    // ---- guards ----

    public function test_token_flag_and_unknown_store_guards(): void
    {
        $this->store('a');
        $this->getJson('/api/v1/stores/a/stock')->assertStatus(401);
        $this->withToken('wrong')->getJson('/api/v1/stores/a/stock')->assertStatus(401);
        $this->withToken(self::TOKEN)->getJson('/api/v1/stores/a/stock')->assertOk();

        config(['sociamart.service_token' => '']);
        $this->withToken('')->getJson('/api/v1/stores/a/stock')->assertStatus(503);

        config(['sociamart.service_token' => self::TOKEN, 'sociamart.enabled' => false]);
        $this->withToken(self::TOKEN)->getJson('/api/v1/stores/a/stock')->assertNotFound();
    }

    public function test_store_without_usable_link_is_404(): void
    {
        [$tenant] = $this->store('a');
        $this->withToken(self::TOKEN)->getJson('/api/v1/stores/nope/stock')->assertNotFound();

        SociamartLink::where('tenant_id', $tenant->id)->update(['sync_enabled' => false]);
        $this->withToken(self::TOKEN)->getJson('/api/v1/stores/a/stock')->assertNotFound();
        $this->deduct('a', 'o1', [$this->line('v1', 1)])->assertNotFound();

        SociamartLink::where('tenant_id', $tenant->id)->update(['sync_enabled' => true, 'online_branch_id' => null]);
        $this->withToken(self::TOKEN)->getJson('/api/v1/stores/a/stock')->assertNotFound();

        SociamartLink::where('tenant_id', $tenant->id)->delete();
        $this->withToken(self::TOKEN)->getJson('/api/v1/stores/a/stock')->assertNotFound();
    }

    // ---- read ----

    public function test_read_returns_online_branch_count_for_linked_tracked_products_only(): void
    {
        [$tenant, $online, , $p1] = $this->store('a', 7);
        $this->product($tenant, 'v2', $online, 3);
        $this->product($tenant, 'svc', $online, 5, ['is_service' => true]);
        Product::create(['tenant_id' => $tenant->id, 'name' => 'Unlinked', 'slug' => 'unlinked', 'price' => 1]);

        $items = $this->withToken(self::TOKEN)->getJson('/api/v1/stores/a/stock')->assertOk()->json('items');
        $this->assertSame([['variant_id' => 'v1', 'quantity' => 7], ['variant_id' => 'v2', 'quantity' => 3]], $items);

        $this->withToken(self::TOKEN)->getJson('/api/v1/stores/a/stock?variant_ids=v2')->assertExactJson(['items' => [['variant_id' => 'v2', 'quantity' => 3]]]);
        $this->withToken(self::TOKEN)->getJson('/api/v1/stores/a/stock?variant_ids[]=v1&variant_ids[]=zzz')->assertExactJson(['items' => [['variant_id' => 'v1', 'quantity' => 7]]]);
    }

    // ---- deduct ----

    public function test_same_order_number_twice_deducts_once(): void
    {
        [, $online, $shop, $p] = $this->store('a', 10);

        $this->deduct('a', 'ORD-1', [$this->line('v1', 3)])->assertCreated()->assertJsonPath('replayed', false);
        $this->deduct('a', 'ORD-1', [$this->line('v1', 3)])->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('items.0.quantity', 3);

        $this->assertSame(7, $this->on($p, $online));
        $this->assertSame(50, $this->on($p, $shop), 'other branches are never touched');
        $this->assertSame(1, DB::table('stock_deductions')->count());
        $this->assertSame(1, InventoryAdjustment::where('type', AdjustmentType::SociamartOrder)->count());
    }

    public function test_same_order_number_with_different_body_is_409_and_changes_nothing(): void
    {
        [, $online, , $p] = $this->store('a', 10);
        $this->deduct('a', 'ORD-1', [$this->line('v1', 3)])->assertCreated();
        $this->deduct('a', 'ORD-1', [$this->line('v1', 4)])->assertStatus(409);
        $this->assertSame(7, $this->on($p, $online));
    }

    public function test_repeated_variant_lines_are_summed_and_hash_is_order_independent(): void
    {
        [$tenant, $online, , $p] = $this->store('a', 10);
        $p2 = $this->product($tenant, 'v2', $online, 10);

        $this->deduct('a', 'O', [$this->line('v1', 1), $this->line('v2', 2), $this->line('v1', 1)])->assertCreated();
        $this->assertSame(8, $this->on($p, $online));
        $this->deduct('a', 'O', [$this->line('v2', 2), $this->line('v1', 2)])->assertOk()->assertJsonPath('replayed', true);
        $this->assertSame(8, $this->on($p2, $online));
    }

    public function test_insufficient_stock_leaves_nothing_deducted_and_the_key_is_not_burned(): void
    {
        [$tenant, $online, , $p1] = $this->store('a', 5);
        $p2 = $this->product($tenant, 'v2', $online, 1);

        $this->deduct('a', 'ORD-1', [$this->line('v1', 2), $this->line('v2', 2)])
            ->assertStatus(422)->assertJsonValidationErrors('items');

        $this->assertSame(5, $this->on($p1, $online));
        $this->assertSame(1, $this->on($p2, $online));
        $this->assertSame(0, DB::table('stock_deductions')->count());
        $this->assertSame(0, InventoryAdjustment::count());

        Inventory::where('product_id', $p2->id)->update(['quantity_on_hand' => 5]); // restocked
        $this->deduct('a', 'ORD-1', [$this->line('v1', 2), $this->line('v2', 2)])->assertCreated();
        $this->assertSame(3, $this->on($p1, $online));
        $this->assertSame(3, $this->on($p2, $online));
    }

    public function test_unknown_untracked_and_invalid_input_are_422_with_no_change(): void
    {
        [$tenant, $online, , $p] = $this->store('a', 10);
        $this->product($tenant, 'svc', $online, 0, ['is_service' => true]);
        $this->product($tenant, 'food', $online, 0, ['is_food' => true]);

        $this->deduct('a', 'O1', [$this->line('v1', 1), $this->line('ghost', 1)])->assertStatus(422)->assertJsonPath('errors.items.0', fn ($m) => str_contains($m, 'ghost'));
        $this->deduct('a', 'O2', [$this->line('svc', 1)])->assertStatus(422);
        $this->deduct('a', 'O3', [$this->line('food', 1)])->assertStatus(422);
        foreach ([0, -1, 1.5, '2', 100001] as $bad) {
            $this->deduct('a', 'O4', [['variant_id' => 'v1', 'quantity' => $bad]])->assertStatus(422);
        }
        $this->deduct('a', 'O5', [])->assertStatus(422);
        $this->postJson('/api/v1/stores/a/stock/deductions', ['items' => [$this->line('v1', 1)]], ['Authorization' => 'Bearer '.self::TOKEN])->assertStatus(422);

        $this->assertSame(10, $this->on($p, $online));
        $this->assertSame(0, DB::table('stock_deductions')->count());
    }

    public function test_history_and_low_stock_event_are_recorded(): void
    {
        Event::fake([LowStockReached::class]);
        [, $online, , $p] = $this->store('a', 10);
        Inventory::where('product_id', $p->id)->where('branch_id', $online->id)->update(['low_stock_threshold' => 5]);

        $this->deduct('a', 'ORD-1', [$this->line('v1', 6)])->assertCreated();

        $adj = InventoryAdjustment::firstOrFail();
        $this->assertSame(AdjustmentType::SociamartOrder, $adj->type);
        $this->assertSame([10, 4, -6], [$adj->quantity_before, $adj->quantity_after, $adj->quantity_change]);
        $this->assertSame('sociamart_order', $adj->reference_type);
        Event::assertDispatched(LowStockReached::class);

        $this->restock('a', ['order_number' => 'ORD-1'])->assertCreated();
        $this->assertSame(AdjustmentType::SociamartCancel, InventoryAdjustment::latest('id')->first()->type);
    }

    // ---- restock ----

    public function test_cancel_returns_stock_and_second_cancel_returns_it_once(): void
    {
        [, $online, , $p] = $this->store('a', 10);
        $this->deduct('a', 'ORD-1', [$this->line('v1', 4)])->assertCreated();

        $this->restock('a', ['order_number' => 'ORD-1'])->assertCreated()->assertJsonPath('items.0.quantity', 4);
        $this->assertSame(10, $this->on($p, $online));
        $this->restock('a', ['order_number' => 'ORD-1'])->assertOk()->assertJsonPath('replayed', true);
        $this->assertSame(10, $this->on($p, $online));
    }

    public function test_restock_of_unknown_order_is_404_and_failed_deduction_is_not_restockable(): void
    {
        $this->store('a', 1);
        $this->restock('a', ['order_number' => 'never'])->assertNotFound();
        $this->deduct('a', 'big', [$this->line('v1', 5)])->assertStatus(422);
        $this->restock('a', ['order_number' => 'big'])->assertNotFound();
    }

    public function test_partial_returns_never_exceed_what_was_deducted(): void
    {
        [, $online, , $p] = $this->store('a', 10);
        $this->deduct('a', 'ORD-1', [$this->line('v1', 5)])->assertCreated();

        $this->restock('a', ['order_number' => 'ORD-1', 'restock_id' => 'r1', 'items' => [$this->line('v1', 2)]])->assertCreated();
        $this->assertSame(7, $this->on($p, $online));
        // retry of r1 is a no-op, a different body for r1 conflicts
        $this->restock('a', ['order_number' => 'ORD-1', 'restock_id' => 'r1', 'items' => [$this->line('v1', 2)]])->assertOk();
        $this->restock('a', ['order_number' => 'ORD-1', 'restock_id' => 'r1', 'items' => [$this->line('v1', 3)]])->assertStatus(409);
        $this->assertSame(7, $this->on($p, $online));

        // a partial return needs its own restock_id, so it can never take the plain cancel's key
        $this->restock('a', ['order_number' => 'ORD-1', 'items' => [$this->line('v1', 1)]])->assertStatus(422);
        $this->restock('a', ['order_number' => 'ORD-1', 'restock_id' => 'cancel', 'items' => [$this->line('v1', 1)]])->assertStatus(422);
        $this->restock('a', ['order_number' => 'ORD-1', 'restock_id' => 'r2', 'items' => [$this->line('v1', 4)]])->assertStatus(422);
        $this->restock('a', ['order_number' => 'ORD-1', 'restock_id' => 'r2', 'items' => [$this->line('other', 1)]])->assertStatus(422);
        $this->assertSame(7, $this->on($p, $online));

        // a full cancel afterwards returns only the remaining 3, then nothing is left
        $this->restock('a', ['order_number' => 'ORD-1'])->assertCreated()->assertJsonPath('items.0.quantity', 3);
        $this->assertSame(10, $this->on($p, $online));
        $this->restock('a', ['order_number' => 'ORD-1', 'restock_id' => 'r3'])->assertStatus(422);
        $this->restock('a', ['order_number' => 'ORD-1', 'restock_id' => 'r4', 'items' => [$this->line('v1', 1)]])->assertStatus(422);
        $this->assertSame(10, $this->on($p, $online));
    }

    // ---- isolation ----

    public function test_store_slug_confines_every_call_to_that_store(): void
    {
        [, $onlineA, , $pA] = $this->store('a', 10, 'va');
        [$tenantB, $onlineB, , $pB] = $this->store('b', 10, 'vb');

        // B's variant through A's slug: unknown, nothing moves anywhere
        $this->deduct('a', 'X1', [$this->line('vb', 1)])->assertStatus(422);
        $this->assertSame(10, $this->on($pB, $onlineB));

        // order numbers are per store
        $this->deduct('a', 'SAME', [$this->line('va', 2)])->assertCreated();
        $this->deduct('b', 'SAME', [$this->line('vb', 3)])->assertCreated();
        $this->assertSame([8, 7], [$this->on($pA, $onlineA), $this->on($pB, $onlineB)]);

        // reading and restocking through the wrong slug sees nothing
        $items = $this->withToken(self::TOKEN)->getJson('/api/v1/stores/a/stock')->json('items');
        $this->assertSame([['variant_id' => 'va', 'quantity' => 8]], $items);
        $this->withToken(self::TOKEN)->getJson('/api/v1/stores/a/stock?variant_ids=vb')->assertExactJson(['items' => []]);
        $this->restock('a', ['order_number' => 'SAME', 'items' => [$this->line('vb', 1)]])->assertStatus(422);
        $this->assertSame(7, $this->on($pB, $onlineB));
    }

    public function test_item_link_pointing_at_another_tenants_product_is_not_used(): void
    {
        [$tenantA, $onlineA] = $this->store('a', 10, 'va');
        [, $onlineB, , $pB] = $this->store('b', 10, 'vb');
        // corrupt link: A's variant -> B's product
        SociamartItemLink::create(['tenant_id' => $tenantA->id, 'sociamart_variant_id' => 'evil', 'product_id' => $pB->id]);

        $this->deduct('a', 'X', [$this->line('evil', 1)])->assertStatus(422);
        $this->assertSame(10, $this->on($pB, $onlineB));
    }
}
