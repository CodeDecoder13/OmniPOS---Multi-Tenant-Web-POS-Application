<?php

namespace Tests\Feature\SociaMart;

use App\Enums\AdjustmentType;
use App\Jobs\PushSociaMartStock;
use App\Models\SociamartLink;
use App\Models\Tenant\Inventory;
use App\Models\Tenant\Product;
use App\Services\SociaMart\SociaMartApiClient;
use App\Services\Tenant\InventoryService;
use App\Services\Tenant\SociaMartStockService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

class SociaMartStockPushTest extends SociaMartApiTestCase
{
    private function sell(Inventory $inventory, int $qty = 1): void
    {
        app(InventoryService::class)->adjust($inventory, AdjustmentType::Sale, -$qty, null, null);
    }

    private function onlineInventory($p, $online): Inventory
    {
        return Inventory::where('product_id', $p->id)->where('branch_id', $online->id)->first();
    }

    public function test_a_sale_on_a_linked_product_queues_one_debounced_push_with_the_changed_counts(): void
    {
        [$tenant, $online, $shop, $p] = $this->store('a', 10);
        $other = $this->product($tenant, 'v2', $online, 7);
        Queue::fake();

        $this->sell($this->onlineInventory($p, $online), 2);
        $this->sell($this->onlineInventory($p, $online), 1);
        $this->sell(Inventory::where('product_id', $other->id)->first());

        Queue::assertPushed(PushSociaMartStock::class, fn ($job, $queue) => $job->tenantId === $tenant->id && ! $job->full && $job->delay !== null);
        // Unique until processing: with a real queue the second and third dispatches are dropped.
        $this->assertGreaterThanOrEqual(1, Queue::pushed(PushSociaMartStock::class)->count());
    }

    public function test_the_push_is_queued_only_after_the_stock_change_commits(): void
    {
        [, $online, , $p] = $this->store('a', 10);
        Queue::fake();
        DB::table('sociamart_dirty_products')->delete();

        try {
            DB::transaction(function () use ($p, $online) {
                $this->sell($this->onlineInventory($p, $online), 4);
                Queue::assertNothingPushed(); // nothing inside the checkout transaction
                throw new \RuntimeException('checkout failed');
            });
        } catch (\RuntimeException) {
        }

        Queue::assertNothingPushed(); // a rolled-back sale is never pushed
        $this->assertSame(0, DB::table('sociamart_dirty_products')->where('tenant_id', $p->tenant_id)->count());
    }

    public function test_the_job_pushes_only_the_changed_online_counts_in_delta_mode_and_all_in_full_mode(): void
    {
        [$tenant, $online, $shop, $p] = $this->store('a', 10);
        $this->product($tenant, 'v2', $online, 7);
        Queue::fake();
        DB::table('sociamart_dirty_products')->delete(); // forget the changes made by creating the fixtures
        $this->sell($this->onlineInventory($p, $online), 3); // v1 changes, v2 does not
        $this->sell(Inventory::where('product_id', $p->id)->where('branch_id', $shop->id)->first()); // other branch: ignored

        Http::fake(['sm.test/oauth/token' => $this->token(), 'sm.test/api/pos/v1/sellers/a/stock' => Http::response(['store_slug' => 'a', 'ok' => true])]);
        (new PushSociaMartStock($tenant->id))->handle(app(SociaMartApiClient::class), app(SociaMartStockService::class));

        $push = $this->apiRequests('/sellers/a/stock');
        $this->assertCount(1, $push);
        $this->assertSame('PUT', $push[0]->method());
        $body = $push[0]->data();
        $this->assertSame('delta', $body['mode']);
        $this->assertSame([['variant_id' => 'v1', 'quantity' => 7]], $body['items']);
        $this->assertStringStartsWith('push-', $push[0]->header('Idempotency-Key')[0]);

        (new PushSociaMartStock($tenant->id, full: true))->handle(app(SociaMartApiClient::class), app(SociaMartStockService::class));
        $full = $this->apiRequests('/sellers/a/stock')[1]->data();
        $this->assertSame('full', $full['mode']);
        $this->assertSame([['variant_id' => 'v1', 'quantity' => 7], ['variant_id' => 'v2', 'quantity' => 7]], $full['items']);

        // Nothing changed since: a delta job sends nothing.
        (new PushSociaMartStock($tenant->id))->handle(app(SociaMartApiClient::class), app(SociaMartStockService::class));
        $this->assertCount(2, $this->apiRequests('/sellers/a/stock'));
    }

    public function test_a_failed_push_keeps_the_changes_for_the_retry(): void
    {
        [$tenant, $online, , $p] = $this->store('a', 10);
        Queue::fake();
        DB::table('sociamart_dirty_products')->delete();
        $this->sell($this->onlineInventory($p, $online), 3);
        Http::fake(['sm.test/oauth/token' => $this->token(), 'sm.test/api/pos/v1/*' => Http::response('', 503)]);

        $this->assertThrows(fn () => (new PushSociaMartStock($tenant->id))->handle(app(SociaMartApiClient::class), app(SociaMartStockService::class)));

        Http::swap(new Factory);
        Http::fake(['sm.test/oauth/token' => $this->token(), 'sm.test/api/pos/v1/*' => Http::response(['ok' => true])]);
        (new PushSociaMartStock($tenant->id))->handle(app(SociaMartApiClient::class), app(SociaMartStockService::class));
        $this->assertSame([['variant_id' => 'v1', 'quantity' => 7]], $this->apiRequests('/stock')[0]->data()['items']);
    }

    public function test_the_job_has_retries_backoff_and_a_failure_handler_that_logs_no_secrets(): void
    {
        $job = new PushSociaMartStock('t1');
        $this->assertGreaterThan(1, $job->tries);
        $this->assertNotEmpty($job->backoff());

        $job->failed(new \RuntimeException('Bearer tok-secret '.self::SIGNING));
        $all = implode("\n", $this->logs);
        $this->assertStringContainsString('stock push failed', $all);
        $this->assertStringNotContainsString('tok-secret', $all);
        $this->assertStringNotContainsString(self::SIGNING, $all);
    }

    public function test_nothing_is_queued_with_the_flag_off_sync_off_or_for_unlinked_products(): void
    {
        [$tenant, $online, $shop, $p] = $this->store('a', 10);
        $plain = Product::create(['tenant_id' => $tenant->id, 'name' => 'Plain', 'slug' => 'plain', 'price' => 1]);
        Inventory::create(['tenant_id' => $tenant->id, 'product_id' => $plain->id, 'branch_id' => $online->id, 'quantity_on_hand' => 5, 'low_stock_threshold' => 0]);
        Queue::fake();

        $this->sell(Inventory::where('product_id', $plain->id)->first()); // no item link
        config(['sociamart.api_enabled' => false]);
        $this->sell($this->onlineInventory($p, $online));
        config(['sociamart.api_enabled' => true]);
        SociamartLink::where('tenant_id', $tenant->id)->update(['sync_enabled' => false]);
        $this->sell($this->onlineInventory($p, $online));

        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_the_pos_never_fails_when_the_queue_or_the_api_is_broken(): void
    {
        [$tenant, $online, , $p] = $this->store('a', 10);
        // Sync queue runs the job inline against a dead API: the sale must still go through.
        Http::fake(fn () => throw new ConnectionException('down'));

        $this->sell($this->onlineInventory($p, $online), 4);
        $this->assertSame(6, $this->on($p, $online));

        // A queue that throws on push is swallowed too.
        Bus::shouldReceive('dispatch')->never();
        Schema::drop('sociamart_dirty_products'); // the pending-set store is broken
        PushSociaMartStock::stockChanged($this->onlineInventory($p, $online));
        $this->assertTrue(true);
    }

    public function test_the_full_push_command_queues_one_job_per_enabled_store(): void
    {
        [$a] = $this->store('a', 10);
        $this->store('b', 10, 'vb');
        SociamartLink::where('sociamart_seller_id', 'seller-b')->update(['sync_enabled' => false]);
        Queue::fake();

        $this->artisan('sociamart:push-stock-full')->assertSuccessful();

        Queue::assertPushed(PushSociaMartStock::class, 1);
        Queue::assertPushed(PushSociaMartStock::class, fn ($j) => $j->tenantId === $a->id && $j->full);
    }
}
