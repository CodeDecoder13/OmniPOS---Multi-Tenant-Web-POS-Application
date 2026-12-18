<?php

namespace Tests\Feature\Auth;

use App\Enums\BusinessType;
use App\Enums\SubscriptionStatus;
use App\Models\Plan;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\Tenant\Branch;
use App\Models\Tenant\Product;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\Central\RegisterService;
use App\Services\PlanLimitService;
use App\Services\Tenant\BranchService;
use App\Services\Tenant\ProductService;
use Database\Seeders\PlanSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Socialite\Facades\Socialite;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SociaMartPlansTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'whsec_test';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'sociamart.enabled' => true, 'sociamart.base_url' => 'https://sm.test',
            'sociamart.client_id' => 'cid', 'sociamart.client_secret' => 'sec',
            'sociamart.redirect' => 'http://localhost/auth/sociamart/callback',
            'sociamart.webhook_secret' => self::SECRET,
        ]);
    }

    private function store(string $plan, string $seller = 'seller-a', ?User $owner = null): Tenant
    {
        return app(RegisterService::class)->createTenantForUser(
            $owner ?? User::factory()->create(), 'Store '.$seller, $plan, BusinessType::Other, null, $seller,
        );
    }

    private function member(Tenant $tenant, string $roleSlug, array $userAttrs = []): User
    {
        $user = User::factory()->create($userAttrs);
        TenantUser::create(['user_id' => $user->id, 'tenant_id' => $tenant->id, 'role_id' => Role::where('tenant_id', $tenant->id)->where('slug', $roleSlug)->value('id')]);

        return $user;
    }

    // ---- plans ----

    public function test_sociamart_plans_exist_with_the_pricing_table_numbers(): void
    {
        $rows = Plan::whereIn('slug', array_keys(config('sociamart.plan_map')))->get()->keyBy('slug');

        $this->assertSame(['micro', 'small', 'medium', 'enterprise'], $rows->keys()->sort(fn ($a, $b) => array_search($a, ['micro', 'small', 'medium', 'enterprise']) <=> array_search($b, ['micro', 'small', 'medium', 'enterprise']))->values()->all());
        foreach (['micro' => [1, 2, 100], 'small' => [2, 4, 500], 'medium' => [5, 11, 5000], 'enterprise' => [null, null, null]] as $slug => $limits) {
            $this->assertSame($limits, [$rows[$slug]->max_branches, $rows[$slug]->max_users, $rows[$slug]->max_products], $slug);
            $this->assertTrue($rows[$slug]->isFree());
        }
    }

    public function test_seeder_is_idempotent_and_leaves_existing_plans_alone(): void
    {
        Plan::where('slug', 'enterprise')->update(['price' => 3999, 'name' => 'Enterprise legacy']);
        Plan::create(['name' => 'Free', 'slug' => 'free', 'price' => 0, 'features' => [], 'max_branches' => 1, 'max_users' => 3, 'max_products' => 100]);
        $tenant = $this->store('free');
        $count = Plan::count();

        $this->seed(PlanSeeder::class);
        $this->seed(PlanSeeder::class);

        $this->assertSame($count + 1, Plan::count()); // only "pro" was missing
        $this->assertSame(1, Plan::where('slug', 'micro')->count());
        $this->assertSame('Enterprise legacy', Plan::where('slug', 'enterprise')->value('name'));
        $this->assertSame('free', $tenant->fresh()->subscription->plan->slug);
    }

    // ---- limits ----

    /** @return array<string, array{string, int, int, int}> */
    public static function limits(): array
    {
        return ['micro' => ['micro', 1, 2, 100], 'small' => ['small', 2, 4, 500], 'medium' => ['medium', 5, 11, 5000]];
    }

    #[DataProvider('limits')]
    public function test_creation_is_blocked_at_exactly_the_plan_numbers(string $plan, int $branches, int $users, int $products): void
    {
        $tenant = $this->store($plan);
        $owner = $tenant->owner;

        // Branches: through the real service.
        $branchService = app(BranchService::class);
        for ($i = 1; $i <= $branches; $i++) {
            $branchService->create($tenant, ['name' => "B$i", 'code' => "B$i"], $owner->id);
        }
        $this->assertThrows(fn () => $branchService->create($tenant, ['name' => 'X', 'code' => 'X'], $owner->id), DomainException::class);
        $this->assertSame($branches, Branch::where('tenant_id', $tenant->id)->count());

        // Users: the owner counts as one member.
        for ($i = 1; $i < $users; $i++) {
            PlanLimitService::ensureWithinLimit($tenant, 'users');
            $this->member($tenant, 'cashier');
        }
        $this->assertThrows(fn () => PlanLimitService::ensureWithinLimit($tenant, 'users'), DomainException::class);
        $this->assertSame($users, TenantUser::where('tenant_id', $tenant->id)->count());

        // Products: bulk insert up to one below the cap, then the real service takes the last one and refuses the next.
        $rows = [];
        for ($i = 1; $i < $products; $i++) {
            $rows[] = ['tenant_id' => $tenant->id, 'name' => "P$i", 'slug' => "p$i", 'price' => 1, 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($rows, 1000) as $chunk) {
            Product::insert($chunk);
        }
        $productService = app(ProductService::class);
        $productService->create($tenant, ['name' => 'Last', 'slug' => 'last', 'price' => 1], $owner->id);
        $this->assertThrows(fn () => $productService->create($tenant, ['name' => 'Over', 'slug' => 'over', 'price' => 1], $owner->id), DomainException::class);
        $this->assertSame($products, Product::where('tenant_id', $tenant->id)->count());
    }

    public function test_enterprise_is_unlimited(): void
    {
        $tenant = $this->store('enterprise');
        $service = app(BranchService::class);
        for ($i = 1; $i <= 8; $i++) {
            $service->create($tenant, ['name' => "B$i", 'code' => "B$i"], $tenant->owner_id);
        }
        $this->assertSame(8, Branch::where('tenant_id', $tenant->id)->count());
    }

    #[DataProvider('lapsed')]
    public function test_a_lapsed_plan_blocks_creation_but_deletes_nothing(string $status): void
    {
        $tenant = $this->store('small');
        app(BranchService::class)->create($tenant, ['name' => 'B1', 'code' => 'B1'], $tenant->owner_id);
        $tenant->subscription->update(['status' => $status]);

        $this->assertThrows(fn () => app(BranchService::class)->create($tenant->fresh(), ['name' => 'B2', 'code' => 'B2'], $tenant->owner_id), DomainException::class);
        $this->assertThrows(fn () => PlanLimitService::ensureWithinLimit($tenant->fresh(), 'users'), DomainException::class);
        $this->assertThrows(fn () => app(ProductService::class)->create($tenant->fresh(), ['name' => 'P', 'slug' => 'p', 'price' => 1], $tenant->owner_id), DomainException::class);
        $this->assertSame(1, Branch::where('tenant_id', $tenant->id)->count());
        $this->assertSame(1, TenantUser::where('tenant_id', $tenant->id)->count());
    }

    public static function lapsed(): array
    {
        return ['past due' => ['past_due'], 'expired' => ['expired']];
    }

    public function test_a_smaller_plan_keeps_existing_data(): void
    {
        $tenant = $this->store('medium');
        for ($i = 1; $i <= 3; $i++) {
            app(BranchService::class)->create($tenant, ['name' => "B$i", 'code' => "B$i"], $tenant->owner_id);
        }

        $this->signedPlanSync(['seller_id' => 'seller-a', 'plan' => 'micro'])->assertOk();

        $this->assertSame(3, Branch::where('tenant_id', $tenant->id)->count());
        $this->assertThrows(fn () => app(BranchService::class)->create($tenant->fresh(), ['name' => 'B4', 'code' => 'B4'], $tenant->owner_id), DomainException::class);
    }

    // ---- gating and permissions over HTTP ----

    public function test_ai_insights_needs_medium_and_receipt_design_needs_enterprise(): void
    {
        Plan::firstOrCreate(['slug' => 'free'], ['name' => 'Free', 'price' => 0, 'features' => [], 'max_branches' => 1, 'max_users' => 3, 'max_products' => 100]);
        foreach (['free' => [403, 403], 'micro' => [403, 403], 'small' => [403, 403], 'medium' => [200, 403], 'enterprise' => [200, 200]] as $plan => [$ai, $receipt]) {
            $tenant = $this->store($plan, "s-$plan");
            $this->actingAs($tenant->owner);
            $this->get("/{$tenant->slug}/ai-insights")->assertStatus($ai);
            $this->get("/{$tenant->slug}/receipt-customization")->assertStatus($receipt);
        }
    }

    public function test_cashier_cannot_open_reports_but_manager_can(): void
    {
        $tenant = $this->store('medium');

        $this->actingAs($this->member($tenant, 'cashier'))->get("/{$tenant->slug}/reports")->assertForbidden();
        $this->actingAs($this->member($tenant, 'admin'))->get("/{$tenant->slug}/reports")->assertOk();
    }

    // ---- sign-in: roles ----

    private function signIn(array $info): TestResponse
    {
        Http::swap(new Factory);
        Http::fake([
            'sm.test/oauth/token' => Http::response(['access_token' => 'tok', 'token_type' => 'Bearer']),
            'sm.test/api/oauth/userinfo' => Http::response($info + ['id' => 'sm-staff', 'name' => 'Staff', 'email_verified' => true, 'seller_id' => 'seller-a']),
        ]);
        auth()->logout();
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        $location = $this->get('/auth/sociamart/redirect')->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $q);
        $flow = array_intersect_key(session()->all(), ['state' => 1, 'code_verifier' => 1]);
        Socialite::forgetDrivers();

        return $this->withSession($flow)->get('/auth/sociamart/callback?'.http_build_query(['code' => 'abc', 'state' => $q['state']]));
    }

    private function staff(Tenant $tenant, string $roleSlug): User
    {
        return $this->member($tenant, $roleSlug, ['email' => 'staff@example.com', 'sociamart_user_id' => 'sm-staff']);
    }

    private function roleOf(Tenant $tenant, User $user): string
    {
        return TenantUser::where('tenant_id', $tenant->id)->where('user_id', $user->id)->first()->role->slug;
    }

    public function test_manager_maps_to_admin_and_cashier_to_cashier(): void
    {
        $tenant = $this->store('small');
        $user = $this->staff($tenant, 'staff');

        $this->signIn(['pos_role' => 'manager'])->assertRedirect('/dashboard');
        $this->assertSame('admin', $this->roleOf($tenant, $user));
        $this->assertAuthenticatedAs($user);

        $this->signIn(['pos_role' => 'cashier'])->assertRedirect('/dashboard');
        $this->assertSame('cashier', $this->roleOf($tenant, $user)); // a downgrade takes effect
        $this->get("/{$tenant->slug}/reports")->assertForbidden();
    }

    public function test_main_account_maps_to_owner(): void
    {
        $tenant = $this->store('small');
        $user = $this->staff($tenant, 'admin');

        $this->signIn(['pos_role' => 'main']);

        $this->assertSame('owner', $this->roleOf($tenant, $user));
    }

    public function test_staff_without_a_membership_never_join_a_store(): void
    {
        $tenant = $this->store('small');
        $other = $this->store('small', 'seller-b');
        $user = $this->staff($other, 'cashier'); // member of store B only

        $this->signIn(['pos_role' => 'manager']); // payload names seller A

        $this->assertFalse(TenantUser::where('tenant_id', $tenant->id)->where('user_id', $user->id)->exists());
        $this->assertSame('cashier', $this->roleOf($other, $user));
    }

    public function test_removed_role_ends_access(): void
    {
        $tenant = $this->store('small');
        $user = $this->staff($tenant, 'admin');

        $this->signIn(['pos_role' => null])->assertRedirect('/login')->assertSessionHas('sociamart_error');

        $this->assertGuest();
        $this->assertFalse(TenantUser::where('tenant_id', $tenant->id)->where('user_id', $user->id)->value('is_active'));
        $this->assertSame(2, TenantUser::where('tenant_id', $tenant->id)->count()); // nothing deleted

        $this->signIn(['pos_role' => 'weird-role'])->assertRedirect('/login');
        $this->assertGuest();

        // Even a still-open session is cut off by the membership check.
        $this->actingAs($user)->withSession(['sociamart_checked_at' => now()->timestamp])->get("/{$tenant->slug}/reports")->assertForbidden();
    }

    public function test_the_owner_is_never_demoted_or_locked_out_by_the_payload(): void
    {
        $tenant = $this->store('small', owner: User::factory()->create(['email' => 'o@example.com', 'sociamart_user_id' => 'sm-staff']));

        $this->signIn(['pos_role' => 'cashier'])->assertRedirect('/dashboard');
        $this->assertSame('owner', $this->roleOf($tenant, $tenant->owner));

        $this->signIn(['pos_role' => null])->assertRedirect('/dashboard');
        $this->assertTrue((bool) TenantUser::where('tenant_id', $tenant->id)->where('user_id', $tenant->owner_id)->value('is_active'));
    }

    public function test_sociamart_sessions_are_capped_and_have_no_remember_cookie(): void
    {
        $tenant = $this->store('small');
        $user = $this->staff($tenant, 'admin');

        $response = $this->signIn(['pos_role' => 'manager']);
        $response->assertRedirect('/dashboard');
        $this->assertEmpty(array_filter($response->headers->getCookies(), fn ($c) => str_starts_with($c->getName(), 'remember_web')));

        // Fresh stamp: fine. Stale stamp: logged out and sent back to SociaMart.
        $this->actingAs($user)->withSession(['sociamart_checked_at' => now()->timestamp])->get("/{$tenant->slug}/reports")->assertOk();
        $this->withSession(['sociamart_checked_at' => now()->subMinutes(config('sociamart.session_max_minutes') + 1)->timestamp])
            ->get("/{$tenant->slug}/reports")->assertRedirect('/auth/sociamart/redirect');
        $this->assertGuest();
    }

    public function test_stale_session_on_an_inertia_or_json_request_does_not_redirect_an_xhr_to_sociamart(): void
    {
        $tenant = $this->store('small');
        $user = $this->staff($tenant, 'admin');
        $stale = ['sociamart_checked_at' => now()->subMinutes(config('sociamart.session_max_minutes') + 1)->timestamp];

        $this->actingAs($user)->withSession($stale)->get("/{$tenant->slug}/reports", ['X-Inertia' => 'true'])
            ->assertStatus(409)->assertHeader('X-Inertia-Location', '/auth/sociamart/redirect');
        $this->actingAs($user)->withSession($stale)->getJson("/{$tenant->slug}/reports")->assertUnauthorized();
    }

    public function test_main_account_gets_a_store_even_when_enterprise_is_a_priced_legacy_plan(): void
    {
        Plan::where('slug', 'enterprise')->update(['price' => 3999]); // production: PlanSeeder ran before step 5

        $this->signIn(['pos_role' => 'main', 'email' => 'main@example.com', 'plan' => 'enterprise'])->assertRedirectContains('/setup');

        $this->assertSame('enterprise', Tenant::where('sociamart_seller_id', 'seller-a')->first()->subscription->plan->slug);
    }

    // ---- sign-in: plan ----

    public function test_plan_changes_on_sign_in(): void
    {
        $tenant = $this->store('micro');
        $this->staff($tenant, 'admin');

        $this->signIn(['pos_role' => 'manager', 'plan' => 'medium', 'plan_status' => 'active']);
        $this->assertSame('medium', $tenant->fresh()->subscription->plan->slug);

        $this->signIn(['pos_role' => 'manager', 'plan' => 'medium', 'plan_status' => 'past_due']);
        $this->assertSame(SubscriptionStatus::PastDue, $tenant->fresh()->subscription->status);

        $this->signIn(['pos_role' => 'manager', 'plan' => 'bogus']);
        $this->assertSame('medium', $tenant->fresh()->subscription->plan->slug); // unknown plan: no change, sign-in still works
        $this->assertAuthenticated();
    }

    public function test_sign_in_cannot_change_another_sellers_plan(): void
    {
        $a = $this->store('micro');
        $b = $this->store('micro', 'seller-b');
        $this->staff($a, 'admin');

        $this->signIn(['pos_role' => 'manager', 'plan' => 'enterprise']); // seller-a

        $this->assertSame('enterprise', $a->fresh()->subscription->plan->slug);
        $this->assertSame('micro', $b->fresh()->subscription->plan->slug);
    }

    // ---- signed plan-sync call ----

    private function signedPlanSync(array $body, array $over = [])
    {
        $json = json_encode($body);
        $ts = (string) ($over['ts'] ?? time());
        $sig = $over['sig'] ?? 'sha256='.hash_hmac('sha256', $ts.'.'.$json, $over['secret'] ?? self::SECRET);

        return $this->call('POST', '/api/sociamart/plan-sync', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_SOCIAMART_TIMESTAMP' => $ts, 'HTTP_X_SOCIAMART_SIGNATURE' => $sig,
        ], $json);
    }

    public function test_signed_call_changes_plan_and_status(): void
    {
        $tenant = $this->store('micro');

        $this->signedPlanSync(['seller_id' => 'seller-a', 'plan' => 'medium'])->assertOk();
        $this->assertSame('medium', $tenant->fresh()->subscription->plan->slug);

        $this->signedPlanSync(['seller_id' => 'seller-a', 'plan' => 'medium', 'plan_status' => 'expired'])->assertOk();
        $this->assertSame(SubscriptionStatus::Expired, $tenant->fresh()->subscription->status);
        $this->assertThrows(fn () => PlanLimitService::ensureWithinLimit($tenant->fresh(), 'branches'), DomainException::class);
    }

    public function test_signed_call_rejections_change_nothing(): void
    {
        $tenant = $this->store('micro');
        $other = $this->store('micro', 'seller-b');
        $body = ['seller_id' => 'seller-a', 'plan' => 'medium'];

        $this->signedPlanSync($body, ['secret' => 'wrong'])->assertUnauthorized();
        $this->signedPlanSync($body, ['sig' => 'sha256=abc'])->assertUnauthorized();
        $this->signedPlanSync($body, ['ts' => time() - 3600])->assertUnauthorized();
        $this->signedPlanSync($body, ['ts' => time() + 3600])->assertUnauthorized();
        $this->signedPlanSync(['seller_id' => 'nobody', 'plan' => 'medium'])->assertNotFound();
        $this->signedPlanSync(['seller_id' => 'seller-a', 'plan' => 'platinum'])->assertStatus(422);
        $this->signedPlanSync($body + ['plan_status' => 'weird'])->assertStatus(422);
        $this->postJson('/api/sociamart/plan-sync', $body)->assertUnauthorized(); // unsigned
        $this->post('/api/sociamart/plan-sync', $body)->assertUnauthorized()->assertJsonPath('message', 'Stale or missing timestamp.'); // no Accept header: still JSON

        $this->assertSame('micro', $tenant->fresh()->subscription->plan->slug);
        $this->assertSame('micro', $other->fresh()->subscription->plan->slug);
    }

    public function test_replayed_call_is_rejected(): void
    {
        $tenant = $this->store('micro');
        $ts = time();
        $body = ['seller_id' => 'seller-a', 'plan' => 'medium'];

        $this->signedPlanSync($body, ['ts' => $ts])->assertOk();
        $tenant->subscription->update(['plan_id' => Plan::where('slug', 'micro')->value('id')]);

        $this->signedPlanSync($body, ['ts' => $ts])->assertStatus(409);
        $this->assertSame('micro', $tenant->fresh()->subscription->plan->slug);
    }

    public function test_signed_call_for_seller_a_cannot_alter_seller_b(): void
    {
        $a = $this->store('micro');
        $b = $this->store('small', 'seller-b');

        $this->signedPlanSync(['seller_id' => 'seller-a', 'plan' => 'enterprise', 'plan_status' => 'past_due'])->assertOk();

        $this->assertSame('small', $b->fresh()->subscription->plan->slug);
        $this->assertSame(SubscriptionStatus::Active, $b->fresh()->subscription->status);
        $this->assertSame('enterprise', $a->fresh()->subscription->plan->slug);
    }

    public function test_endpoint_is_off_without_the_flag_or_secret(): void
    {
        $this->store('micro');

        config(['sociamart.enabled' => false]);
        $this->signedPlanSync(['seller_id' => 'seller-a', 'plan' => 'medium'])->assertNotFound();

        config(['sociamart.enabled' => true, 'sociamart.webhook_secret' => '']);
        $this->signedPlanSync(['seller_id' => 'seller-a', 'plan' => 'medium'], ['secret' => ''])->assertStatus(503);
    }
}
