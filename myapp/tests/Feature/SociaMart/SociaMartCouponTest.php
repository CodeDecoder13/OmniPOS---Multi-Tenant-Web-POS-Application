<?php

namespace Tests\Feature\SociaMart;

use App\Enums\BusinessType;
use App\Enums\OrderStatus;
use App\Models\Role;
use App\Models\SociamartLink;
use App\Models\Tenant;
use App\Models\Tenant\Branch;
use App\Models\Tenant\Inventory;
use App\Models\Tenant\Order;
use App\Models\Tenant\Product;
use App\Models\Tenant\SociamartCouponRedemption;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\Central\RegisterService;
use App\Services\Tenant\PosService;
use App\Services\Tenant\PromotionService;
use App\Services\Tenant\RefundService;
use Database\Seeders\PlanSeeder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SociaMartCouponTest extends SociaMartApiTestCase
{
    private Tenant $tenant;

    private User $owner;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
        config(['sociamart.enabled' => true]);

        $this->owner = User::factory()->create();
        $this->tenant = app(RegisterService::class)->createTenantForUser($this->owner, 'Store a', 'small', BusinessType::Other, null, 'seller-a');
        $this->tenant->update(['slug' => 'a']);
        $branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'Shop', 'code' => 'SH']);
        TenantUser::where('tenant_id', $this->tenant->id)->where('user_id', $this->owner->id)->update(['branch_id' => $branch->id]);
        SociamartLink::create(['tenant_id' => $this->tenant->id, 'sociamart_seller_id' => 'seller-a', 'sync_enabled' => true]);
        $this->product = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'Tea', 'slug' => 'tea', 'price' => 100]);
        Inventory::create(['tenant_id' => $this->tenant->id, 'product_id' => $this->product->id, 'branch_id' => $branch->id, 'quantity_on_hand' => 100, 'low_stock_threshold' => 0]);
    }

    private function fakeRedeem(array|int $answer = [], ?callable $onCall = null): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'sm.test/oauth/token' => $this->token(),
            'sm.test/api/pos/v1/sellers/a/coupons/redeem' => function ($request) use ($answer, $onCall) {
                $onCall && $onCall($request);
                if (is_int($answer)) {
                    return Http::response(['error' => $answer === 422 ? 'expired' : 'x'], $answer);
                }
                $body = json_decode($request->body(), true);

                return Http::response(array_replace_recursive([
                    'store_slug' => 'a', 'redemption_id' => $body['redemption_id'], 'status' => 'redeemed',
                    'discount' => ['type' => 'amount', 'value' => 50, 'max_amount' => null], 'label' => 'Summer 50',
                ], $answer));
            },
        ]);
    }

    private function redeem(string $code = 'SAVE50', float $subtotal = 200)
    {
        return $this->actingAs($this->owner)->postJson('/a/pos/coupons/redeem', ['code' => $code, 'subtotal' => $subtotal]);
    }

    private function sell(array $extra = [], int $qty = 2): Order
    {
        $data = $extra + [
            'items' => [['product_id' => $this->product->id, 'quantity' => $qty]],
            'payments' => [['method' => 'cash', 'amount' => 1000]], 'order_type' => 'take_out',
        ];
        $branchId = TenantUser::where('tenant_id', $this->tenant->id)->where('user_id', $this->owner->id)->value('branch_id');

        return app(PosService::class)->checkout($this->tenant->fresh(), $data, $this->owner->id, $branchId);
    }

    private function redemptionCalls(): int
    {
        return count($this->apiRequests('/coupons/redeem'));
    }

    public function test_a_shared_code_redeems_and_checkout_stores_the_discount_as_a_promotion_line(): void
    {
        $this->fakeRedeem();

        $res = $this->redeem()->assertOk()->assertJsonPath('success', true)->assertJsonPath('discount', 50);
        $id = $res->json('coupon.redemption_id');

        $call = $this->apiRequests('/coupons/redeem')[0];
        $this->assertSame('POST', $call->method());
        $this->assertSame($id, $call->header('Idempotency-Key')[0]);
        $this->assertSame('SAVE50', $call->data()['code']);
        $this->assertSame(200.0, (float) $call->data()['order']['subtotal']);
        $this->assertArrayNotHasKey('customer', $call->data());
        $this->assertNotEmpty($call->header('X-SociaMart-Signature')[0]); // signed like the other writes

        $order = $this->sell(['coupon_redemption_id' => $id]);

        $this->assertEquals(50, $order->promotion_discount);
        $this->assertEquals(150, $order->total); // 2 x 100 - 50
        $this->assertSame('SOCIAMART', $order->promotion->code);
        $this->assertSame($order->id, SociamartCouponRedemption::where('redemption_id', $id)->value('order_id'));
    }

    public function test_percent_coupons_use_the_cap_from_sociamart_and_never_exceed_the_order(): void
    {
        $this->fakeRedeem(['discount' => ['type' => 'percent', 'value' => 50, 'max_amount' => 30]]);
        $id = $this->redeem()->assertOk()->json('coupon.redemption_id');
        $this->assertEquals(30, $this->sell(['coupon_redemption_id' => $id])->promotion_discount); // 50% of 200 = 100, capped at 30

        $this->fakeRedeem(['discount' => ['type' => 'amount', 'value' => 5000]]);
        $this->actingAs($this->owner)->withSession([])->flushSession();
        $id = $this->redeem('BIG')->assertOk()->json('coupon.redemption_id');
        $order = $this->sell(['coupon_redemption_id' => $id]);
        $this->assertEquals(200, $order->promotion_discount); // never more than the order
        $this->assertEquals(0, $order->total);
    }

    public function test_an_invalid_or_expired_code_is_refused_and_the_sale_goes_on_without_it(): void
    {
        $this->fakeRedeem(422);
        $this->redeem()->assertStatus(422)->assertJsonPath('success', false)->assertJsonPath('message', 'That coupon has expired.');
        $this->assertSame(0, SociamartCouponRedemption::count());

        $this->assertEquals(200, $this->sell()->total);
    }

    public function test_with_the_api_down_the_error_is_shown_and_checkout_still_works(): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['sm.test/oauth/token' => $this->token(), 'sm.test/api/pos/v1/*' => Http::response('', 503)]);
        $this->redeem()->assertStatus(503)->assertJsonPath('unavailable', true)->assertJsonPath('success', false);

        Http::swap(new Factory);
        Http::fake(fn () => throw new ConnectionException('down'));
        $this->redeem()->assertStatus(503);

        $this->assertEquals(200, $this->sell()->total);
    }

    public function test_both_flags_and_sync_enabled_gate_the_call(): void
    {
        $this->fakeRedeem();
        config(['sociamart.api_enabled' => false]);
        $this->redeem()->assertStatus(503);
        config(['sociamart.api_enabled' => true, 'sociamart.enabled' => false]);
        $this->redeem()->assertStatus(503);
        config(['sociamart.enabled' => true]);
        SociamartLink::where('tenant_id', $this->tenant->id)->update(['sync_enabled' => false]);
        $this->redeem()->assertStatus(503);

        $this->assertSame(0, $this->redemptionCalls());
    }

    public function test_a_double_submit_or_retry_redeems_exactly_once(): void
    {
        $this->fakeRedeem();

        $a = $this->redeem()->assertOk()->json('coupon.redemption_id');
        $b = $this->redeem()->assertOk()->json('coupon.redemption_id'); // double click / retry, same cart
        $c = $this->redeem('save50')->assertOk()->json('coupon.redemption_id'); // same code in another case

        $this->assertSame($a, $b);
        $this->assertSame($a, $c);
        $this->assertSame(1, $this->redemptionCalls());
        $this->assertSame(1, SociamartCouponRedemption::count());

        // A different code (the first was dropped from the cart) gets its own redemption; the sale still takes only one id.
        $other = $this->redeem('OTHER')->assertOk()->json('coupon.redemption_id');
        $this->assertNotSame($a, $other);
        $this->assertSame(2, $this->redemptionCalls());

        // The checkout uses it once; a second checkout with the same id is refused.
        $this->sell(['coupon_redemption_id' => $a]);
        $this->expectExceptionMessage('no longer available');
        $this->sell(['coupon_redemption_id' => $a]);
    }

    public function test_a_retry_after_a_5xx_sends_the_same_redemption_id_first_sale_and_next_sale(): void
    {
        config(['sociamart.api_retries' => 0]);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        $statuses = [503, 200, 503, 200];
        Http::fake([
            'sm.test/oauth/token' => $this->token(),
            'sm.test/api/pos/v1/sellers/a/coupons/redeem' => function ($request) use (&$statuses) {
                $status = array_shift($statuses);
                $body = json_decode($request->body(), true);

                return $status !== 200 ? Http::response('', $status) : Http::response(['store_slug' => 'a', 'redemption_id' => $body['redemption_id'],
                    'status' => 'redeemed', 'discount' => ['type' => 'amount', 'value' => 50, 'max_amount' => null], 'label' => '']);
            },
        ]);

        $this->redeem()->assertStatus(503); // SociaMart may have redeemed before failing
        $a = $this->redeem()->assertOk()->json('coupon.redemption_id');
        $this->sell(['coupon_redemption_id' => $a]);
        $this->redeem()->assertStatus(503);
        $this->redeem()->assertOk();

        $keys = array_map(fn ($r) => $r->header('Idempotency-Key')[0], $this->apiRequests('/coupons/redeem'));
        $this->assertSame($keys[0], $keys[1]);
        $this->assertSame($keys[2], $keys[3]);
        $this->assertNotSame($keys[0], $keys[2]);
    }

    public function test_an_answer_too_large_for_the_columns_grants_nothing(): void
    {
        foreach ([['discount' => ['type' => 'amount', 'value' => 1e12]], ['discount' => ['type' => 'amount', 'value' => 50, 'max_amount' => 1e12]]] as $bad) {
            $this->fakeRedeem($bad);
            $this->actingAs($this->owner)->flushSession();
            $this->redeem()->assertStatus(503);
        }
        $this->assertSame(0, SociamartCouponRedemption::count());
    }

    public function test_the_next_sale_gets_a_new_redemption(): void
    {
        $this->fakeRedeem();
        $a = $this->redeem()->json('coupon.redemption_id');
        $this->sell(['coupon_redemption_id' => $a]);

        $b = $this->redeem()->assertOk()->json('coupon.redemption_id'); // new sale, new attempt

        $this->assertNotSame($a, $b);
        $this->assertSame(2, $this->redemptionCalls());
    }

    public function test_an_amount_sent_by_the_browser_is_ignored(): void
    {
        $this->fakeRedeem();
        $id = $this->redeem()->json('coupon.redemption_id');

        // Through the real checkout route: no field can carry a coupon amount, and extra fields are dropped by validation.
        $this->actingAs($this->owner)->postJson('/a/pos/shifts/open', ['user_id' => $this->owner->id, 'starting_cash' => 0])->assertOk();
        $res = $this->actingAs($this->owner)->postJson('/a/pos/checkout', [
            'items' => [['product_id' => $this->product->id, 'quantity' => 2]],
            'payments' => [['method' => 'cash', 'amount' => 1000]], 'order_type' => 'take_out',
            'coupon_redemption_id' => $id, 'promotion_discount' => 190, 'coupon_amount' => 190, 'discount' => 190,
        ])->assertOk();

        $this->assertEquals(50, $res->json('order.promotion_discount'));
        $this->assertEquals(150, $res->json('order.total'));

        // Made-up or foreign ids are refused.
        $this->expectExceptionMessage('no longer available');
        $this->sell(['coupon_redemption_id' => (string) Str::uuid()]);
    }

    public function test_a_coupon_and_a_promotion_cannot_be_combined_and_a_failed_checkout_keeps_the_coupon_for_a_retry(): void
    {
        $this->fakeRedeem();
        $id = $this->redeem()->json('coupon.redemption_id');
        app(PromotionService::class)->seedPresetDiscounts($this->tenant);
        $pwd = Tenant\Promotion::where('tenant_id', $this->tenant->id)->where('code', 'PWD20')->value('id');

        try {
            $this->sell(['coupon_redemption_id' => $id, 'promotion_id' => $pwd]);
            $this->fail('combined discounts were accepted');
        } catch (ValidationException) {
        }
        try {
            $this->sell(['coupon_redemption_id' => $id, 'payments' => [['method' => 'cash', 'amount' => 1]]]); // underpaid: rolls back
        } catch (ValidationException) {
        }

        $this->assertNull(SociamartCouponRedemption::where('redemption_id', $id)->value('order_id'));
        $this->assertEquals(150, $this->sell(['coupon_redemption_id' => $id])->total);
    }

    public function test_local_preset_discounts_are_unchanged_and_need_no_api(): void
    {
        Http::preventStrayRequests();
        app(PromotionService::class)->seedPresetDiscounts($this->tenant);
        $pwd = Tenant\Promotion::where('tenant_id', $this->tenant->id)->where('code', 'PWD20')->first();

        $order = $this->sell(['promotion_id' => $pwd->id]);

        $this->assertEquals(40, $order->promotion_discount); // 20% of 200, not 20 pesos
        $this->assertEquals(160, $order->total);
        Http::assertNothingSent();
    }

    public function test_a_refund_of_a_coupon_order_is_consistent(): void
    {
        $this->fakeRedeem();
        $id = $this->redeem()->json('coupon.redemption_id');
        $order = $this->sell(['coupon_redemption_id' => $id]); // total 150

        $refund = app(RefundService::class)->processRefund($this->tenant, $order, ['type' => 'full'], $this->owner->id);

        $this->assertEquals(150, $refund->amount); // what the customer paid, not the undiscounted 200
        $order->refresh();
        $this->assertEquals(150, $order->refunded_amount);
        $this->assertSame(OrderStatus::Refunded, $order->status);
        $this->assertSame(100, Inventory::where('product_id', $this->product->id)->value('quantity_on_hand')); // stock back
    }

    public function test_another_sellers_answer_is_dropped_and_nothing_is_stored(): void
    {
        $this->fakeRedeem(['store_slug' => 'b']);

        $this->redeem()->assertStatus(503);

        $this->assertSame(0, SociamartCouponRedemption::count());
    }

    public function test_a_malformed_answer_grants_nothing(): void
    {
        foreach ([['discount' => ['type' => 'percent', 'value' => 150]], ['discount' => ['type' => 'amount', 'value' => -5]], ['status' => 'pending'], ['redemption_id' => 'other']] as $bad) {
            $this->fakeRedeem($bad);
            $this->actingAs($this->owner)->flushSession();
            $this->redeem()->assertStatus(503);
        }
        $this->assertSame(0, SociamartCouponRedemption::count());
    }

    public function test_staff_without_the_discount_permission_cannot_redeem(): void
    {
        $this->fakeRedeem();
        $cashier = User::factory()->create();
        $branchId = TenantUser::where('tenant_id', $this->tenant->id)->value('branch_id');
        TenantUser::create(['user_id' => $cashier->id, 'tenant_id' => $this->tenant->id, 'branch_id' => $branchId, 'role_id' => Role::where('tenant_id', $this->tenant->id)->where('slug', 'cashier')->value('id')]);
        Role::where('tenant_id', $this->tenant->id)->where('slug', 'cashier')->first()->permissions()->detach();

        $this->actingAs($cashier)->postJson('/a/pos/coupons/redeem', ['code' => 'X', 'subtotal' => 10])->assertForbidden();
        $this->assertSame(0, $this->redemptionCalls());
    }

    public function test_no_code_token_or_secret_reaches_the_logs(): void
    {
        $this->fakeRedeem();
        $this->redeem('SECRETCODE99')->assertOk();
        $this->fakeRedeem(422);
        $this->actingAs($this->owner)->flushSession();
        $this->redeem('SECRETCODE99')->assertStatus(422);

        $all = implode("\n", $this->logs);
        $this->assertStringContainsString('coupons.redeem', $all);
        foreach (['SECRETCODE99', 'tok-1', 'client-secret-abc', self::SIGNING, 'Summer 50'] as $secret) {
            $this->assertStringNotContainsString($secret, $all);
        }
        $this->assertStringNotContainsString('SECRETCODE99', json_encode(SociamartCouponRedemption::all()->toArray())); // not stored either
    }
}
