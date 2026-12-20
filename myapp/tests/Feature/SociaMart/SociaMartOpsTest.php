<?php

namespace Tests\Feature\SociaMart;

use App\Enums\BusinessType;
use App\Jobs\PushSociaMartStock;
use App\Models\Admin;
use App\Models\Role;
use App\Models\SociamartLink;
use App\Models\Tenant;
use App\Models\Tenant\Branch;
use App\Models\Tenant\Inventory;
use App\Models\TenantUser;
use App\Models\User;
use App\Notifications\SociaMartSyncAlertNotification;
use App\Services\Central\RegisterService;
use App\Services\SociaMart\SociaMartApiClient;
use App\Services\SociaMart\SociaMartApiException;
use App\Services\SociaMart\SociaMartHealth;
use App\Services\Tenant\SociaMartStockService;
use Database\Seeders\PlanSeeder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Laravel\Socialite\Facades\Socialite;

class SociaMartOpsTest extends SociaMartApiTestCase
{
    // ---- sociamart:link-store and the owner's settings action ----

    private function plainStore(string $slug = 'a'): array
    {
        $this->seed(PlanSeeder::class);
        $owner = User::factory()->create();
        $tenant = app(RegisterService::class)->createTenantForUser($owner, 'Store '.$slug, 'small', BusinessType::Other, null, 'seller-'.$slug);
        $tenant->update(['slug' => $slug]);
        SociamartLink::create(['tenant_id' => $tenant->id, 'sociamart_seller_id' => 'seller-'.$slug, 'sync_enabled' => false]);

        return [$tenant->fresh(), $owner, Branch::create(['tenant_id' => $tenant->id, 'name' => 'Web Shop', 'code' => 'WEB'])];
    }

    public function test_link_store_sets_sync_and_the_online_branch_by_id_or_name_and_can_disable(): void
    {
        [$tenant, , $branch] = $this->plainStore();

        $this->artisan('sociamart:link-store', ['slug' => 'a', '--online-branch' => $branch->id])->assertSuccessful();
        $link = SociamartLink::where('tenant_id', $tenant->id)->first();
        $this->assertTrue($link->sync_enabled);
        $this->assertSame($branch->id, $link->online_branch_id);

        $this->artisan('sociamart:link-store', ['slug' => 'a', '--disable' => true])->assertSuccessful();
        $link->refresh();
        $this->assertFalse($link->sync_enabled);
        $this->assertSame($branch->id, $link->online_branch_id); // the branch stays

        $link->update(['online_branch_id' => null]);
        $this->artisan('sociamart:link-store', ['slug' => 'a', '--online-branch' => 'web shop'])->assertSuccessful();
        $this->assertSame($branch->id, $link->fresh()->online_branch_id);
    }

    public function test_link_store_rejects_a_branch_of_another_store_and_unknown_stores(): void
    {
        $this->plainStore('a');
        $foreign = Branch::create(['tenant_id' => Tenant::create(['id' => 'other', 'name' => 'O', 'slug' => 'other', 'owner_id' => User::factory()->create()->id])->id, 'name' => 'Foreign', 'code' => 'F']);

        $this->artisan('sociamart:link-store', ['slug' => 'a', '--online-branch' => $foreign->id])->assertFailed();
        $this->artisan('sociamart:link-store', ['slug' => 'a', '--online-branch' => 'Foreign'])->assertFailed();
        $this->artisan('sociamart:link-store', ['slug' => 'nope'])->assertFailed();

        $link = SociamartLink::first();
        $this->assertNull($link->online_branch_id);
        $this->assertFalse($link->sync_enabled);
    }

    public function test_the_owner_can_link_from_the_settings_page_but_not_with_a_foreign_branch_or_as_staff(): void
    {
        config(['sociamart.enabled' => true]);
        [$tenant, $owner, $branch] = $this->plainStore();
        $foreign = Branch::create(['tenant_id' => Tenant::create(['id' => 'other', 'name' => 'O', 'slug' => 'other', 'owner_id' => User::factory()->create()->id])->id, 'name' => 'Foreign', 'code' => 'F']);

        $this->actingAs($owner)->put('/a/settings/sociamart', ['sync_enabled' => true, 'online_branch_id' => $foreign->id])->assertSessionHasErrors('online_branch_id');
        $this->assertFalse(SociamartLink::first()->sync_enabled);

        $this->actingAs($owner)->put('/a/settings/sociamart', ['sync_enabled' => true, 'online_branch_id' => $branch->id])->assertSessionHasNoErrors();
        $this->assertTrue(SociamartLink::first()->sync_enabled);

        $admin = User::factory()->create();
        TenantUser::create(['user_id' => $admin->id, 'tenant_id' => $tenant->id, 'role_id' => Role::where('tenant_id', $tenant->id)->where('slug', 'admin')->value('id')]);
        $this->actingAs($admin)->put('/a/settings/sociamart', ['sync_enabled' => false])->assertForbidden();
        $this->assertTrue(SociamartLink::first()->sync_enabled);
    }

    public function test_the_settings_page_shows_the_last_success_times_and_status(): void
    {
        config(['sociamart.enabled' => true]);
        [$tenant, $owner, $branch] = $this->plainStore();
        SociamartLink::first()->update(['sync_enabled' => true, 'online_branch_id' => $branch->id]);
        DB::table('sociamart_order_cursors')->insert(['tenant_id' => $tenant->id, 'failure_count' => 0, 'last_success_at' => now()->subMinutes(2), 'last_plan_sync_at' => now()->subMinutes(5), 'last_stock_push_at' => now()->subMinutes(9), 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($owner)->get('/a/settings')->assertInertia(fn ($page) => $page
            ->where('sociamart.status', 'ok')->where('sociamart.sync_enabled', true)
            ->has('sociamart.orders_at')->has('sociamart.plan_at')->has('sociamart.stock_at')->has('sociamart.branches', 1));
    }

    // ---- retry a failed order ----

    public function test_retry_order_clears_only_a_failed_row_and_the_order_is_then_applied_again(): void
    {
        [$tenant, $online, , $p] = $this->store('a', 1);
        $stock = app(SociaMartStockService::class);
        $failed = $stock->deduct($tenant, $online->id, 'SM-1', ['v1' => 5]); // only 1 in stock
        $done = $stock->deduct($tenant, $online->id, 'SM-2', ['v1' => 1]);
        $this->assertSame('failed', $failed['status']);
        $this->assertSame('deducted', $done['status']);

        $this->artisan('sociamart:retry-order', ['slug' => 'a', 'order_number' => 'SM-2'])->assertFailed(); // deducted: never touched
        $this->assertSame('completed', DB::table('stock_deductions')->where('order_number', 'SM-2')->value('status'));
        $this->artisan('sociamart:retry-order', ['slug' => 'a', 'order_number' => 'SM-9'])->assertFailed();
        $this->artisan('sociamart:retry-order', ['slug' => 'nope', 'order_number' => 'SM-1'])->assertFailed();
        $this->assertSame('failed', DB::table('stock_deductions')->where('order_number', 'SM-1')->value('status'));

        $this->artisan('sociamart:retry-order', ['slug' => 'a', 'order_number' => 'SM-1'])->assertSuccessful();
        $this->assertSame(0, DB::table('stock_deductions')->where('order_number', 'SM-1')->count());
        $this->assertSame(0, $this->on($p, $online)); // retry did not move stock by itself

        Inventory::where('product_id', $p->id)->where('branch_id', $online->id)->update(['quantity_on_hand' => 10]);
        $again = $stock->deduct($tenant, $online->id, 'SM-1', ['v1' => 5]);
        $this->assertSame('deducted', $again['status']);
        $this->assertSame(5, $this->on($p, $online));
    }

    public function test_retry_order_never_touches_another_stores_order(): void
    {
        [$a, $onlineA] = $this->store('a', 1);
        $this->store('b', 1, 'vb');
        app(SociaMartStockService::class)->deduct($a, $onlineA->id, 'SM-1', ['v1' => 5]);

        $this->artisan('sociamart:retry-order', ['slug' => 'b', 'order_number' => 'SM-1'])->assertFailed();

        $this->assertSame(1, DB::table('stock_deductions')->where('order_number', 'SM-1')->count());
    }

    // ---- health alerts ----

    private function enabledStore(): array
    {
        [$tenant, $online] = $this->store('a', 10);
        $tenant->update(['name' => 'Alpha']);
        Admin::create(['name' => 'Root', 'email' => 'root@example.com', 'password' => 'x', 'is_active' => true]);
        SociamartLink::where('tenant_id', $tenant->id)->update(['updated_at' => now()->subHour()]);

        return [$tenant, $online];
    }

    private function health(array $columns): void
    {
        DB::table('sociamart_order_cursors')->updateOrInsert(['tenant_id' => Tenant::first()->id], $columns + ['created_at' => now()->subHour(), 'updated_at' => now()]);
    }

    private function healthyColumns(): array
    {
        return ['failure_count' => 0, 'last_success_at' => now()->subMinute(), 'last_plan_sync_at' => now()->subMinutes(5)];
    }

    public function test_a_stale_order_fetch_alerts_once_per_incident_and_a_recovery_notice_follows(): void
    {
        Notification::fake();
        [$tenant] = $this->enabledStore();
        $this->health(array_replace($this->healthyColumns(), ['last_success_at' => now()->subMinutes(11)]));

        $this->artisan('sociamart:check-health')->assertSuccessful();
        $this->artisan('sociamart:check-health')->assertSuccessful(); // still down: no second alert
        $this->artisan('sociamart:check-health')->assertSuccessful();

        Notification::assertSentToTimes(User::find($tenant->owner_id), SociaMartSyncAlertNotification::class, 1);
        Notification::assertSentOnDemandTimes(SociaMartSyncAlertNotification::class, 1);
        Notification::assertSentOnDemand(SociaMartSyncAlertNotification::class, fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === ['root@example.com']);

        $this->health($this->healthyColumns());
        $this->artisan('sociamart:check-health');
        $this->artisan('sociamart:check-health');
        Notification::assertSentToTimes(User::find($tenant->owner_id), SociaMartSyncAlertNotification::class, 2); // one alert, one recovery
        $this->assertFalse(Cache::has("sociamart:health:incident:{$tenant->id}"));

        // A new incident alerts again.
        $this->health(['failure_count' => 5]);
        $this->artisan('sociamart:check-health');
        Notification::assertSentToTimes(User::find($tenant->owner_id), SociaMartSyncAlertNotification::class, 3);
    }

    public function test_repeated_failures_and_a_stale_plan_sync_are_detected(): void
    {
        $this->enabledStore();
        $link = SociamartLink::first();

        $this->health($this->healthyColumns());
        $this->assertSame('ok', app(SociaMartHealth::class)->status($link)['status']);

        $this->health(['failure_count' => 5]);
        $this->assertSame(['repeated_failures'], app(SociaMartHealth::class)->status($link)['problems']);

        $this->health(['failure_count' => 0, 'last_plan_sync_at' => now()->subMinutes(46)]);
        $this->assertSame(['plan_stale'], app(SociaMartHealth::class)->status($link)['problems']);
    }

    public function test_a_new_link_gets_a_grace_period_and_off_stores_are_never_alerted(): void
    {
        Notification::fake();
        [$tenant] = $this->enabledStore();
        SociamartLink::where('tenant_id', $tenant->id)->update(['updated_at' => now()]); // just switched on, never fetched yet

        $this->artisan('sociamart:check-health');
        Notification::assertNothingSent();

        SociamartLink::where('tenant_id', $tenant->id)->update(['sync_enabled' => false, 'updated_at' => now()->subHour()]);
        $this->artisan('sociamart:check-health');
        config(['sociamart.api_enabled' => false]);
        SociamartLink::where('tenant_id', $tenant->id)->update(['sync_enabled' => true]);
        $this->artisan('sociamart:check-health');
        Notification::assertNothingSent();
    }

    public function test_alert_mails_hold_no_secret_and_the_mailer_failure_is_retried_next_run(): void
    {
        [$tenant] = $this->enabledStore();
        $this->health(array_replace($this->healthyColumns(), ['last_success_at' => now()->subMinutes(30)]));

        $mail = (new SociaMartSyncAlertNotification('Alpha', 'a', ['orders_stale', 'plan_stale']))->toMail(User::find($tenant->owner_id));
        $text = implode("\n", [$mail->subject, ...$mail->introLines, $mail->actionUrl]);
        foreach (['client-secret-abc', self::SIGNING, 'cid-123', 'tok-'] as $secret) {
            $this->assertStringNotContainsString($secret, $text);
        }
        $this->assertStringContainsString('10 minutes', $text);

        Notification::shouldReceive('route')->andThrow(new \RuntimeException('smtp down client-secret-abc'));
        $this->artisan('sociamart:check-health')->assertSuccessful();
        $this->assertFalse(Cache::has("sociamart:health:incident:{$tenant->id}")); // not recorded: next run tries again
        $this->assertStringNotContainsString('client-secret-abc', implode("\n", $this->logs));
    }

    public function test_the_plan_sync_and_the_stock_push_record_their_success_time(): void
    {
        [$tenant, $online, , $p] = $this->store('a', 10);
        $this->seed(PlanSeeder::class);
        Queue::fake();
        Http::fake([
            'sm.test/oauth/token' => $this->token(),
            'sm.test/api/pos/v1/sellers/a/stock' => Http::response(['store_slug' => 'a']),
        ]);
        $this->assertNull(DB::table('sociamart_order_cursors')->where('tenant_id', $tenant->id)->value('last_stock_push_at'));

        (new PushSociaMartStock($tenant->id, full: true))->handle(app(SociaMartApiClient::class), app(SociaMartStockService::class));

        $this->assertNotNull(DB::table('sociamart_order_cursors')->where('tenant_id', $tenant->id)->value('last_stock_push_at'));
    }

    // ---- the pending-products set ----

    public function test_a_product_changed_while_a_push_is_running_is_not_lost(): void
    {
        [$tenant, $online, , $p1] = $this->store('a', 10);
        $p2 = $this->product($tenant, 'v2', $online, 5);
        Queue::fake();
        DB::table('sociamart_dirty_products')->delete();
        PushSociaMartStock::stockChanged(Inventory::where('product_id', $p1->id)->where('branch_id', $online->id)->first());

        Http::fake([
            'sm.test/oauth/token' => $this->token(),
            'sm.test/api/pos/v1/sellers/a/stock' => function () use ($p2, $online) {
                // A sale changes another product while this push is in flight.
                PushSociaMartStock::stockChanged(Inventory::where('product_id', $p2->id)->where('branch_id', $online->id)->first());

                return Http::response(['store_slug' => 'a']);
            },
        ]);
        (new PushSociaMartStock($tenant->id))->handle(app(SociaMartApiClient::class), app(SociaMartStockService::class));

        $this->assertSame([$p2->id], DB::table('sociamart_dirty_products')->where('tenant_id', $tenant->id)->pluck('product_id')->map(fn ($v) => (int) $v)->all());

        // Marking the same product again and again is harmless.
        PushSociaMartStock::stockChanged(Inventory::where('product_id', $p2->id)->where('branch_id', $online->id)->first());
        $this->assertSame(1, DB::table('sociamart_dirty_products')->count());
    }

    // ---- client hardening ----

    public function test_a_slug_or_seller_id_that_is_an_array_or_wrong_type_anywhere_is_another_seller(): void
    {
        [$tenant] = $this->store('a', 10);
        foreach ([
            ['store_slug' => 'a', 'staff' => [['store_slug' => ['a']]]],
            ['store_slug' => 'a', 'x' => ['y' => ['seller_slug' => 7]]],
            ['store_slug' => 'a', 'x' => ['seller_id' => ['seller-a']]],
            ['store_slug' => 'a', 'x' => ['seller_id' => 'seller-b']],
            ['store_slug' => ['a']],
        ] as $answer) {
            Http::swap(new Factory);
            Http::fake(['sm.test/oauth/token' => $this->token(), 'sm.test/api/pos/v1/*' => Http::response($answer)]);
            try {
                app(SociaMartApiClient::class)->sellerStaff('a');
                $this->fail('accepted '.json_encode($answer));
            } catch (SociaMartApiException $e) {
                $this->assertTrue($e->sellerMismatch);
            }
        }

        Http::swap(new Factory);
        Http::fake(['sm.test/oauth/token' => $this->token(), 'sm.test/api/pos/v1/*' => Http::response(['store_slug' => 'a', 'seller_id' => 'seller-a', 'staff' => [['store_slug' => 'a']]])]);
        $this->assertArrayHasKey('staff', app(SociaMartApiClient::class)->sellerStaff('a'));
    }

    public function test_the_cached_token_belongs_to_one_client_and_api_address(): void
    {
        $this->store('a', 10);
        Http::fake([
            'sm.test/oauth/token' => Http::sequence()->push(['access_token' => 't-A', 'expires_in' => 3600])->push(['access_token' => 't-B', 'expires_in' => 3600])->push(['access_token' => 't-C', 'expires_in' => 3600]),
            'sm.test/api/pos/v1/*' => Http::response(['store_slug' => 'a', 'seller_id' => 'seller-a', 'staff' => []]),
            'sm2.test/*' => Http::response(['access_token' => 't-C', 'expires_in' => 3600]),
        ]);
        $api = app(SociaMartApiClient::class);

        $api->sellerStaff('a');
        $api->sellerStaff('a');
        $this->assertCount(1, $this->apiRequests('/oauth/token'));

        config(['sociamart.client_id' => 'another-client']); // a new client id never reuses the old token
        $api->sellerStaff('a');
        $this->assertCount(2, $this->apiRequests('/oauth/token'));
        $this->assertSame('Bearer t-B', $this->apiRequests('/sellers/a/staff')[2]->header('Authorization')[0]);
    }

    // ---- sign-in budget and the payload while the API is down ----

    public function test_a_sign_in_sync_uses_a_short_budget_and_stops_when_it_is_spent(): void
    {
        $this->store('a', 10);
        $timeouts = [];
        Http::fake(function ($request, $options) use (&$timeouts) {
            $timeouts[] = $options['timeout'] ?? null;
            throw new ConnectionException('down');
        });

        $started = microtime(true);
        $api = app(SociaMartApiClient::class)->withBudget(8);
        try {
            $api->sellerPlan('a');
        } catch (SociaMartApiException) {
        }

        $this->assertCount(2, $timeouts); // one retry, not four attempts
        $this->assertSame([3.0, 3.0], array_map('floatval', $timeouts)); // 3 second timeout, not 5
        $this->assertLessThan(5, microtime(true) - $started);

        // A spent budget fails at once without any request.
        Http::swap(new Factory);
        Http::preventStrayRequests();
        $this->expectException(SociaMartApiException::class);
        app(SociaMartApiClient::class)->withBudget(0.1)->sellerPlan('a');
    }

    private function signInWith(array $info, array $apiRoutes)
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake($apiRoutes + [
            'sm.test/oauth/token' => $this->token(),
            'sm.test/api/oauth/userinfo' => Http::response($info + ['id' => 'u1', 'name' => 'S', 'email' => 'staff@example.com', 'email_verified' => true, 'seller_id' => 'seller-a']),
        ]);
        $location = $this->get('/auth/sociamart/redirect')->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $q);
        $flow = array_intersect_key(session()->all(), ['state' => 1, 'code_verifier' => 1]);
        Socialite::forgetDrivers();

        return $this->withSession($flow)->get('/auth/sociamart/callback?'.http_build_query(['code' => 'abc', 'state' => $q['state']]));
    }

    private function signInStore(string $role, string $plan = 'small'): array
    {
        config(['sociamart.enabled' => true, 'sociamart.base_url' => 'https://sm.test', 'sociamart.redirect' => 'http://localhost/auth/sociamart/callback']);
        $this->seed(PlanSeeder::class);
        $tenant = app(RegisterService::class)->createTenantForUser(User::factory()->create(), 'Store a', $plan, BusinessType::Other, null, 'seller-a');
        $tenant->update(['slug' => 'a']);
        SociamartLink::create(['tenant_id' => $tenant->id, 'sociamart_seller_id' => 'seller-a', 'sync_enabled' => true]);
        $user = User::factory()->create(['sociamart_user_id' => 'u1', 'email' => 'staff@example.com']);
        TenantUser::create(['user_id' => $user->id, 'tenant_id' => $tenant->id, 'role_id' => Role::where('tenant_id', $tenant->id)->where('slug', $role)->value('id')]);

        return [$tenant->fresh(), $user];
    }

    private function role(Tenant $tenant, User $user): string
    {
        return TenantUser::where('tenant_id', $tenant->id)->where('user_id', $user->id)->first()->role->slug;
    }

    public function test_with_the_api_down_a_removal_or_downgrade_in_the_payload_still_applies_but_never_a_grant(): void
    {
        [$tenant, $user] = $this->signInStore('admin');
        $down = ['sm.test/api/pos/v1/*' => Http::response('', 503)];

        // Downgrade in the payload (admin -> cashier) applies; an upgrade attempt would not.
        $this->signInWith(['pos_role' => 'cashier', 'plan' => 'micro', 'plan_status' => 'past_due'], $down)->assertRedirect('/dashboard');
        $this->assertSame('cashier', $this->role($tenant, $user));
        $this->assertSame('micro', $tenant->fresh()->subscription->plan->slug); // lower plan applies
        $this->assertSame('past_due', $tenant->fresh()->subscription->status->value);

        $this->signInWith(['pos_role' => 'manager', 'plan' => 'enterprise', 'plan_status' => 'active'], $down)->assertRedirect('/dashboard');
        $this->assertSame('cashier', $this->role($tenant, $user)); // no upgrade
        $this->assertSame('micro', $tenant->fresh()->subscription->plan->slug);
        $this->assertSame('past_due', $tenant->fresh()->subscription->status->value); // no recovery from the payload

        $this->flushSession();
        $this->app['auth']->guard()->logout();

        // Removal in the payload: no role means no access, even though the API cannot be asked.
        $this->signInWith(['pos_role' => null], $down)->assertRedirect('/login')->assertSessionHas('sociamart_error');
        $this->assertFalse((bool) TenantUser::where('tenant_id', $tenant->id)->where('user_id', $user->id)->value('is_active'));
    }

    public function test_with_the_api_up_the_payload_is_still_ignored_and_with_the_api_off_it_applies_in_full(): void
    {
        [$tenant, $user] = $this->signInStore('cashier', 'micro');
        $this->signInWith(['pos_role' => 'manager', 'plan' => 'enterprise'], [
            'sm.test/api/pos/v1/sellers/a/plan' => Http::response(['store_slug' => 'a', 'seller_id' => 'seller-a', 'plan' => 'micro']),
            'sm.test/api/pos/v1/sellers/a/staff' => Http::response(['store_slug' => 'a', 'seller_id' => 'seller-a', 'staff' => [['user_id' => 'u1', 'pos_role' => 'cashier']]]),
        ]);
        $this->assertSame('cashier', $this->role($tenant, $user));
        $this->assertSame('micro', $tenant->fresh()->subscription->plan->slug);

        config(['sociamart.api_enabled' => false]);
        $this->signInWith(['pos_role' => 'manager', 'plan' => 'small'], []);
        $this->assertSame('admin', $this->role($tenant, $user)); // unchanged behaviour with the link only
        $this->assertSame('small', $tenant->fresh()->subscription->plan->slug);
    }

    public function test_a_sign_in_with_a_dead_api_finishes_quickly_and_makes_few_requests(): void
    {
        Queue::fake(); // the product import is queued in production, not part of sign in
        $this->signInStore('admin');
        $tries = 0;
        $this->signInWith(['pos_role' => 'manager'], ['sm.test/oauth/token' => function () use (&$tries) {
            if (++$tries === 1) {
                return $this->token(); // the sign-in's own code exchange
            }

            throw new ConnectionException('down'); // the API app login
        }])->assertRedirect('/dashboard');

        $this->assertSame(3, $tries); // the code exchange, then 1 try + 1 retry of the app login (not 4)
    }
}
