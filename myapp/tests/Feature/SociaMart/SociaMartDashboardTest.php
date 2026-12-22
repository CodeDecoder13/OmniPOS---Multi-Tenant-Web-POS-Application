<?php

namespace Tests\Feature\SociaMart;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Http\Controllers\Tenant\DashboardController;
use App\Models\Tenant;
use App\Models\Tenant\Order;
use App\Models\Tenant\Refund;
use App\Services\SociaMart\MirrorSociaMartOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use ReflectionProperty;

/** The Dashboard dates orders by their own date, so SociaMart history shows once the range reaches back to it. */
class SociaMartDashboardTest extends SociaMartApiTestCase
{
    private function order(Tenant $tenant, int $branch, int $product, OrderStatus $status, int $daysAgo, float $total, float $refunded = 0, bool $sociamart = false): Order
    {
        $row = Order::create([
            'tenant_id' => $tenant->id, 'branch_id' => $branch, 'order_number' => ($sociamart ? 'SM' : 'POS').Str::upper(Str::random(8)),
            'subtotal' => $total, 'discount_amount' => 0, 'tax_amount' => 0, 'total' => $total, 'refunded_amount' => $refunded,
            'notes' => $sociamart ? MirrorSociaMartOrder::NOTE : null, 'order_type' => OrderType::TakeOut, 'status' => $status,
            'created_by' => $tenant->owner_id, 'receipt_token' => Str::random(40),
        ]);
        $at = now()->subDays($daysAgo);
        $row->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();
        $row->items()->create(['product_id' => $product, 'product_name' => 'Lego', 'product_price' => $total, 'quantity' => 2, 'subtotal' => $total]);

        return $row;
    }

    /** @return array<string,mixed> the props the Dashboard page receives */
    private function props(Tenant $tenant, array $query = []): array
    {
        $request = Request::create("/{$tenant->slug}/dashboard", 'GET', $query);
        $request->attributes->set('current_tenant', $tenant);
        $request->setUserResolver(fn () => $tenant->owner);
        $request->setLaravelSession(app('session')->driver());
        $response = app(DashboardController::class)->index($request, $tenant->slug);

        $prop = new ReflectionProperty($response, 'props');

        return $prop->getValue($response);
    }

    private function seeded(): Tenant
    {
        [$tenant, $online, , $p] = $this->store('a', 10);
        $this->order($tenant, $online->id, $p->id, OrderStatus::Completed, 40, 100, 10, sociamart: true);
        $this->order($tenant, $online->id, $p->id, OrderStatus::Pending, 50, 70, sociamart: true);
        $this->order($tenant, $online->id, $p->id, OrderStatus::Voided, 115, 60, sociamart: true);

        return $tenant;
    }

    public function test_the_default_windows_do_not_reach_old_orders(): void
    {
        $props = $this->props($this->seeded());

        $this->assertCount(7, $props['salesTrend']);
        $this->assertSame([], $props['ordersByStatus']);
        $this->assertSame([], $props['topProducts']);
        $this->assertSame(0, $props['range']);
    }

    public function test_a_longer_range_counts_sociamart_orders_by_their_own_date(): void
    {
        $props = $this->props($this->seeded(), ['range' => 90]);

        $this->assertSame(['completed' => 1, 'pending' => 1], $props['ordersByStatus'], 'the 115 day old voided order is outside 90 days');
        $this->assertSame([['name' => 'Lego', 'qty' => 2, 'revenue' => 100.0]], $props['topProducts']);
        $this->assertEqualsWithDelta(90.0, array_sum(array_column($props['salesTrend'], 'revenue')), 0.001, 'revenue is completed sales minus refunds; pending is not revenue');
        $this->assertSame(90, $props['range']);
    }

    public function test_the_widest_range_shows_voided_and_pending_orders_and_groups_by_month(): void
    {
        $props = $this->props($this->seeded(), ['range' => 180]);

        $this->assertSame(['completed' => 1, 'pending' => 1, 'voided' => 1], $props['ordersByStatus']);
        $this->assertGreaterThanOrEqual(6, count($props['salesTrend']));
        $this->assertLessThanOrEqual(7, count($props['salesTrend']));
        $this->assertMatchesRegularExpression('/^[A-Z][a-z]{2} \d{4}$/', $props['salesTrend'][0]['date']);
        $this->assertTrue(collect($props['recentOrders'])->every(fn ($o) => $o['sociamart'] === true));
    }

    public function test_an_unknown_range_falls_back_to_the_default(): void
    {
        $props = $this->props($this->seeded(), ['range' => 1234]);

        $this->assertSame(0, $props['range']);
        $this->assertCount(7, $props['salesTrend']);
    }

    public function test_top_products_and_the_payments_chart_are_net_of_a_refund(): void
    {
        [$tenant, $online, , $p] = $this->store('b', 10);
        $order = $this->order($tenant, $online->id, $p->id, OrderStatus::Completed, 2, 100, 40);
        $order->payments()->create(['amount' => 100, 'method' => 'cash', 'status' => 'completed']);

        $refund = Refund::create(['tenant_id' => $tenant->id, 'order_id' => $order->id, 'refund_number' => 'R-1', 'type' => 'partial', 'amount' => 40, 'created_by' => $tenant->owner_id]);
        $refund->items()->create(['order_item_id' => $order->items()->first()->id, 'quantity' => 1, 'amount' => 40]);
        $order->payments()->create(['refund_id' => $refund->id, 'amount' => -40, 'method' => 'cash', 'status' => 'completed']);

        $props = $this->props($tenant, ['range' => 30]);

        $this->assertSame([['name' => 'Lego', 'qty' => 1, 'revenue' => 60.0]], $props['topProducts']);
        $this->assertSame(['cash' => 60.0], $props['paymentsByMethod']);
        $this->assertEqualsWithDelta(60.0, array_sum(array_column($props['salesTrend'], 'revenue')), 0.001);
    }
}
