<?php

namespace Tests\Feature\SociaMart;

use App\Enums\AdjustmentType;
use App\Models\Tenant\Inventory;
use App\Services\SociaMart\SociaMartApiClient;
use App\Services\SociaMart\SociaMartApiException;
use App\Services\Tenant\InventoryService;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

class SociaMartApiClientTest extends SociaMartApiTestCase
{
    private function client(): SociaMartApiClient
    {
        return app(SociaMartApiClient::class);
    }

    private function plan(string $slug = 'a', array $over = [])
    {
        return Http::response($over + ['store_slug' => $slug, 'seller_id' => 'seller-'.$slug, 'plan' => 'small', 'plan_status' => 'active']);
    }

    public function test_http_urls_are_refused_and_nothing_is_sent(): void
    {
        $this->store('a');
        config(['sociamart.api_url' => 'http://sm.test']);

        $this->expectException(SociaMartApiException::class);
        $this->expectExceptionMessage('https');
        try {
            $this->client()->sellerPlan('a');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_plain_http_is_only_allowed_by_the_test_switch(): void
    {
        $this->store('a');
        config(['sociamart.api_url' => 'http://sm.test', 'sociamart.api_allow_insecure_http' => true]);
        Http::fake(['sm.test/oauth/token' => $this->token(), 'sm.test/api/pos/v1/sellers/a/plan' => $this->plan()]);

        $this->assertSame('small', $this->client()->sellerPlan('a')['plan']);
    }

    public function test_every_request_is_signed_and_the_signature_verifies_independently(): void
    {
        $this->store('a');
        Http::fake(['sm.test/oauth/token' => $this->token(), 'sm.test/api/pos/v1/*' => $this->plan()]);

        $this->client()->orders('a', 'cur sor/1');
        $this->client()->reportStockResult('a', 'ORD-1', ['status' => 'deducted']);
        $nonces = [];

        foreach (Http::recorded()->map(fn ($p) => $p[0]) as $request) {
            /** @var Request $request */
            $ts = $request->header('X-SociaMart-Timestamp')[0] ?? null;
            $nonce = $request->header('X-SociaMart-Nonce')[0] ?? null;
            $this->assertNotNull($ts);
            $this->assertEqualsWithDelta(time(), (int) $ts, 5);
            $nonces[] = $nonce;

            // Independent computation of the documented canonical string.
            $parts = parse_url($request->url());
            parse_str($parts['query'] ?? '', $q);
            ksort($q);
            $query = implode('&', array_map(fn ($k, $v) => rawurlencode($k).'='.rawurlencode($v), array_keys($q), $q));
            $canonical = "SOCIAMART-HMAC-SHA256\n".$request->method()."\n".$parts['path']."\n".$query."\n".$ts."\n".$nonce."\n".hash('sha256', $request->body());

            $this->assertSame(hash_hmac('sha256', $canonical, self::SIGNING), $request->header('X-SociaMart-Signature')[0]);
        }

        $this->assertCount(3, $nonces); // token, orders, stock-result
        $this->assertCount(3, array_unique($nonces));
        $this->assertSame('Bearer tok-1', $this->apiRequests()[0]->header('Authorization')[0]);
        $this->assertSame('ORD-1', $this->apiRequests()[1]->header('Idempotency-Key')[0]);
    }

    public function test_5xx_is_retried_three_times_and_each_retry_is_freshly_signed(): void
    {
        $this->store('a');
        Http::fake(['sm.test/oauth/token' => $this->token(), 'sm.test/api/pos/v1/*' => Http::response('oops', 503)]);

        try {
            $this->client()->sellerPlan('a');
            $this->fail('should throw');
        } catch (SociaMartApiException $e) {
            $this->assertSame(503, $e->status);
        }

        $requests = $this->apiRequests();
        $this->assertCount(4, $requests); // first try plus 3 retries
        $this->assertCount(4, array_unique(array_map(fn ($r) => $r->header('X-SociaMart-Nonce')[0], $requests)));
    }

    public function test_connection_errors_are_retried_then_surface_without_leaking(): void
    {
        $this->store('a');
        $calls = 0;
        Http::fake([
            'sm.test/oauth/token' => $this->token(),
            'sm.test/api/pos/v1/*' => function () use (&$calls) {
                $calls++;
                throw new ConnectionException('cURL error 6: Authorization: Bearer tok-1 '.self::SIGNING.' client-secret-abc');
            },
        ]);

        try {
            $this->client()->sellerPlan('a');
            $this->fail('should throw');
        } catch (SociaMartApiException $e) {
            $this->assertNull($e->getPrevious());
            foreach (['tok-1', self::SIGNING, 'client-secret-abc', 'Authorization'] as $secret) {
                $this->assertStringNotContainsString($secret, $e->getMessage().$e->getTraceAsString());
            }
        }
        $this->assertSame(4, $calls);
    }

    public function test_4xx_is_not_retried(): void
    {
        $this->store('a');
        Http::fake(['sm.test/oauth/token' => $this->token(), 'sm.test/api/pos/v1/*' => Http::response(['message' => 'nope'], 422)]);

        $this->assertThrows(fn () => $this->client()->sellerPlan('a'), SociaMartApiException::class);
        $this->assertCount(1, $this->apiRequests());
    }

    public function test_a_401_gets_one_fresh_token_and_one_retry_only(): void
    {
        $this->store('a');
        Http::fake([
            'sm.test/oauth/token' => Http::sequence()->push(['access_token' => 'old', 'expires_in' => 3600])->push(['access_token' => 'new', 'expires_in' => 3600]),
            'sm.test/api/pos/v1/*' => Http::response(['message' => 'expired'], 401),
        ]);

        try {
            $this->client()->sellerPlan('a');
            $this->fail('should throw');
        } catch (SociaMartApiException $e) {
            $this->assertSame(401, $e->status);
        }

        $this->assertCount(2, $this->apiRequests());
        $this->assertSame(['Bearer old', 'Bearer new'], array_map(fn ($r) => $r->header('Authorization')[0], $this->apiRequests()));
        $this->assertCount(2, $this->apiRequests('/oauth/token'));
    }

    public function test_a_token_that_expires_mid_run_is_renewed_once_and_the_call_succeeds(): void
    {
        $this->store('a');
        $answers = [Http::response('', 401), $this->plan(), $this->plan()];
        Http::fake([
            'sm.test/oauth/token' => Http::sequence()->push(['access_token' => 'old', 'expires_in' => 3600])->push(['access_token' => 'new', 'expires_in' => 3600]),
            'sm.test/api/pos/v1/*' => function () use (&$answers) {
                return array_shift($answers);
            },
        ]);

        $this->assertSame('small', $this->client()->sellerPlan('a')['plan']);
        $this->assertSame('small', $this->client()->sellerPlan('a')['plan']); // cached: no third login
        $this->assertCount(2, $this->apiRequests('/oauth/token'));
    }

    public function test_the_token_is_cached_until_five_minutes_before_expiry(): void
    {
        $this->store('a');
        Http::fake(['sm.test/oauth/token' => Http::sequence()->push(['access_token' => 't1', 'expires_in' => 3600])->push(['access_token' => 't2', 'expires_in' => 3600]), 'sm.test/api/pos/v1/*' => $this->plan()]);
        $now = Carbon::now();

        $this->client()->sellerPlan('a');
        Carbon::setTestNow($now->copy()->addSeconds(3200));
        $this->client()->sellerPlan('a');
        $this->assertCount(1, $this->apiRequests('/oauth/token'));

        Carbon::setTestNow($now->copy()->addSeconds(3400)); // inside the last 5 minutes
        $this->client()->sellerPlan('a');
        $this->assertCount(2, $this->apiRequests('/oauth/token'));
        $this->assertSame('Bearer t2', $this->apiRequests()[2]->header('Authorization')[0]);
        $key = 'sociamart:api:token:'.substr(hash('sha256', config('sociamart.client_id').'|'.config('sociamart.api_url')), 0, 16);
        $this->assertNotNull(Cache::get($key));
        $this->assertNotSame('t2', Cache::get($key)); // stored encrypted
    }

    public function test_the_login_asks_for_the_base_scopes_and_the_optional_buyer_scope(): void
    {
        $this->store('a');
        Http::fake(['sm.test/oauth/token' => $this->token(), 'sm.test/api/pos/v1/*' => $this->plan()]);
        $this->client()->sellerPlan('a');

        parse_str($this->apiRequests('/oauth/token')[0]->body(), $form);
        $this->assertSame('client_credentials', $form['grant_type']);
        $this->assertSame('pos:seller:read pos:orders:read pos:stock:write pos:coupons:redeem pos:buyers:read', $form['scope']);
    }

    public function test_an_older_sociamart_that_refuses_the_buyer_scope_still_logs_in_without_it(): void
    {
        $this->store('a');
        Cache::forget('sociamart:optional-scopes-refused');
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/oauth/token')) {
                parse_str($request->body(), $form);

                return str_contains($form['scope'], 'pos:buyers:read')
                    ? Http::response(['error' => 'invalid_scope', 'message' => 'unknown scope'], 400)
                    : $this->token();
            }

            return $this->plan();
        });

        $this->client()->sellerPlan('a');

        $logins = $this->apiRequests('/oauth/token');
        $this->assertCount(2, $logins);
        parse_str($logins[1]->body(), $retry);
        $this->assertSame('pos:seller:read pos:orders:read pos:stock:write pos:coupons:redeem', $retry['scope']);
        $this->assertTrue(Cache::has('sociamart:optional-scopes-refused'));

        // Later logins skip the extra scope without asking again.
        Cache::forget('sociamart:api:token:'.substr(hash('sha256', config('sociamart.client_id').'|'.config('sociamart.api_url')), 0, 16));
        $this->client()->sellerPlan('a');
        $this->assertCount(3, $this->apiRequests('/oauth/token'));
    }

    public function test_another_sellers_slug_or_id_in_a_response_is_dropped_and_logged(): void
    {
        $this->store('a');
        $this->store('b', 5, 'vb');

        foreach ([['store_slug' => 'b'], ['seller_id' => 'seller-b'], ['orders' => [['order_number' => 'X', 'store_slug' => 'b']]]] as $bad) {
            $this->logs = [];
            Http::fake(['sm.test/oauth/token' => $this->token(), 'sm.test/api/pos/v1/*' => $this->plan('a', $bad)]);
            try {
                $this->client()->sellerPlan('a');
                $this->fail('should throw');
            } catch (SociaMartApiException $e) {
                $this->assertTrue($e->sellerMismatch);
            }
            $this->assertNotEmpty(array_filter($this->logs, fn ($l) => str_contains($l, 'another seller')));
            Http::swap(new Factory);
            Http::preventStrayRequests();
            Cache::flush();
        }

        // An answer that does not name the store at all is refused too.
        Http::fake(['sm.test/oauth/token' => $this->token(), 'sm.test/api/pos/v1/*' => Http::response(['plan' => 'enterprise'])]);
        $this->assertThrows(fn () => $this->client()->sellerPlan('a'), SociaMartApiException::class);
    }

    public function test_only_linked_slugs_are_ever_sent(): void
    {
        $this->store('a');

        $this->assertThrows(fn () => $this->client()->sellerPlan('stranger'), SociaMartApiException::class);
        $this->assertThrows(fn () => $this->client()->sellerPlan('../a'), SociaMartApiException::class);
        Http::assertNothingSent();
    }

    public function test_no_secret_token_or_body_reaches_the_logs(): void
    {
        $this->store('a');
        Http::fake([
            'sm.test/oauth/token' => $this->token('tok-secret-1'),
            'sm.test/api/pos/v1/sellers/a/plan' => $this->plan('a', ['customer' => 'Juan Dela Cruz 0917']),
            'sm.test/api/pos/v1/sellers/a/staff' => Http::response('{"customer":"Juan Dela Cruz 0917"}', 500),
        ]);

        $this->client()->sellerPlan('a');
        $this->assertThrows(fn () => $this->client()->sellerStaff('a'), SociaMartApiException::class);

        $this->assertNotEmpty($this->logs);
        $all = implode("\n", $this->logs);
        foreach (['tok-secret-1', 'client-secret-abc', self::SIGNING, 'Bearer', 'Authorization', 'Juan', '0917'] as $secret) {
            $this->assertStringNotContainsString($secret, $all);
        }
        $this->assertStringContainsString('"store":"a"', $all);
        $this->assertStringContainsString('"status":200', $all);
        $this->assertStringContainsString('duration_ms', $all);
    }

    public function test_switched_off_means_no_http_at_all(): void
    {
        [$tenant] = $this->store('a');
        config(['sociamart.api_enabled' => false]);

        $this->assertThrows(fn () => $this->client()->sellerPlan('a'), SociaMartApiException::class);
        $this->artisan('sociamart:sync-sellers')->assertSuccessful();
        $this->artisan('sociamart:pull-orders')->assertSuccessful();
        $this->artisan('sociamart:push-stock-full')->assertSuccessful();
        app(InventoryService::class)->adjust(Inventory::first(), AdjustmentType::Correction, 1, null, null);
        Http::assertNothingSent();
    }

    public function test_the_commands_are_scheduled(): void
    {
        $this->artisan('schedule:list')
            ->expectsOutputToContain('sociamart:sync-sellers')
            ->expectsOutputToContain('sociamart:pull-orders')
            ->expectsOutputToContain('sociamart:push-stock-full')
            ->assertSuccessful();
    }

    public function test_the_app_exposes_no_api_routes(): void
    {
        $uris = collect(Route::getRoutes()->getRoutes())->map(fn ($r) => $r->uri());

        $this->assertSame([], $uris->filter(fn ($u) => $u === 'api' || str_starts_with($u, 'api/'))->values()->all());
        $this->assertFileDoesNotExist(base_path('routes/api.php'));
        $this->getJson('/api/v1/stores/a/stock')->assertNotFound();
        $this->postJson('/api/sociamart/plan-sync', [])->assertNotFound();
    }
}
