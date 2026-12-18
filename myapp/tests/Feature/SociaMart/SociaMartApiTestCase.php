<?php

namespace Tests\Feature\SociaMart;

use App\Models\SociamartLink;
use App\Models\Tenant;
use App\Models\Tenant\Branch;
use App\Models\Tenant\Inventory;
use App\Models\Tenant\Product;
use App\Models\Tenant\SociamartItemLink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

abstract class SociaMartApiTestCase extends TestCase
{
    use RefreshDatabase;

    protected const SIGNING = 'sign-secret-xyz';

    /** @var list<string> every log line (message and context) captured during the test */
    protected array $logs = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config([
            'sociamart.api_enabled' => true, 'sociamart.api_url' => 'https://sm.test',
            'sociamart.client_id' => 'cid-123', 'sociamart.client_secret' => 'client-secret-abc',
            'sociamart.signing_secret' => self::SIGNING, 'sociamart.api_backoff_ms' => [0, 0, 0],
        ]);
        Http::preventStrayRequests();
        Event::listen(MessageLogged::class, fn ($e) => $this->logs[] = $e->message.' '.json_encode($e->context));
    }

    /** A linked store with an online branch and a goods product "v1" holding $stock units online. */
    protected function store(string $slug, int $stock = 10, string $variant = 'v1'): array
    {
        $tenant = Tenant::create(['id' => fake()->uuid(), 'name' => $slug, 'slug' => $slug, 'business_type' => 'retail', 'owner_id' => User::factory()->create()->id, 'sociamart_seller_id' => 'seller-'.$slug]);
        $online = Branch::create(['tenant_id' => $tenant->id, 'name' => 'Online', 'code' => 'ON']);
        $shop = Branch::create(['tenant_id' => $tenant->id, 'name' => 'Shop', 'code' => 'SH']);
        SociamartLink::create(['tenant_id' => $tenant->id, 'sociamart_seller_id' => 'seller-'.$slug, 'online_branch_id' => $online->id, 'sync_enabled' => true]);
        $product = $this->product($tenant, $variant, $online, $stock);
        Inventory::create(['tenant_id' => $tenant->id, 'product_id' => $product->id, 'branch_id' => $shop->id, 'quantity_on_hand' => 50, 'low_stock_threshold' => 0]);

        return [$tenant, $online, $shop, $product];
    }

    protected function product(Tenant $tenant, string $variant, Branch $branch, int $stock, array $attrs = []): Product
    {
        $product = Product::create($attrs + ['tenant_id' => $tenant->id, 'name' => 'P '.$variant, 'slug' => 'p-'.$variant.'-'.$tenant->slug, 'price' => 10]);
        SociamartItemLink::create(['tenant_id' => $tenant->id, 'sociamart_variant_id' => $variant, 'product_id' => $product->id]);
        Inventory::create(['tenant_id' => $tenant->id, 'product_id' => $product->id, 'branch_id' => $branch->id, 'quantity_on_hand' => $stock, 'low_stock_threshold' => 0]);

        return $product;
    }

    protected function on(Product $p, Branch $b): int
    {
        return Inventory::where('product_id', $p->id)->where('branch_id', $b->id)->value('quantity_on_hand');
    }

    /** Requests to the API (not the token endpoint), oldest first. @return list<Request> */
    protected function apiRequests(string $needle = '/api/pos/v1/'): array
    {
        return Http::recorded()->map(fn ($pair) => $pair[0])->filter(fn (Request $r) => str_contains($r->url(), $needle))->values()->all();
    }

    protected function token(string $token = 'tok-1', int $expires = 3600)
    {
        return Http::response(['access_token' => $token, 'token_type' => 'Bearer', 'expires_in' => $expires]);
    }
}
