<?php

namespace Tests\Feature\SociaMart;

use App\Enums\AdjustmentType;
use App\Enums\BusinessType;
use App\Enums\SubscriptionStatus;
use App\Models\Role;
use App\Models\SociamartLink;
use App\Models\Tenant;
use App\Models\Tenant\Inventory;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\Central\RegisterService;
use App\Services\PlanLimitService;
use App\Services\SociaMart\SyncSociaMartSeller;
use App\Services\Tenant\InventoryService;
use Database\Seeders\PlanSeeder;
use DomainException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Laravel\Socialite\Facades\Socialite;

class SociaMartSyncTest extends SociaMartApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
        config(['sociamart.enabled' => true, 'sociamart.base_url' => 'https://sm.test', 'sociamart.redirect' => 'http://localhost/auth/sociamart/callback']);
    }

    private function seller(string $slug, string $plan = 'small'): Tenant
    {
        $tenant = app(RegisterService::class)->createTenantForUser(User::factory()->create(), 'Store '.$slug, $plan, BusinessType::Other, null, 'seller-'.$slug);
        $tenant->update(['slug' => $slug]);
        SociamartLink::create(['tenant_id' => $tenant->id, 'sociamart_seller_id' => 'seller-'.$slug, 'sync_enabled' => true]);

        return $tenant->fresh();
    }

    private function member(Tenant $tenant, string $roleSlug, string $smId): User
    {
        $user = User::factory()->create(['sociamart_user_id' => $smId]);
        TenantUser::create(['user_id' => $user->id, 'tenant_id' => $tenant->id, 'role_id' => Role::where('tenant_id', $tenant->id)->where('slug', $roleSlug)->value('id')]);

        return $user;
    }

    private function fake(string $slug, array $plan, array $staff): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'sm.test/oauth/token' => $this->token(),
            "sm.test/api/pos/v1/sellers/{$slug}/plan" => Http::response($plan + ['store_slug' => $slug, 'seller_id' => 'seller-'.$slug]),
            "sm.test/api/pos/v1/sellers/{$slug}/staff" => Http::response(['store_slug' => $slug, 'seller_id' => 'seller-'.$slug, 'staff' => $staff]),
        ]);
    }

    private function roleOf(Tenant $tenant, User $user): string
    {
        return TenantUser::where('tenant_id', $tenant->id)->where('user_id', $user->id)->first()->role->slug;
    }

    private function active(Tenant $tenant, User $user): bool
    {
        return (bool) TenantUser::where('tenant_id', $tenant->id)->where('user_id', $user->id)->value('is_active');
    }

    public function test_plan_status_and_roles_are_applied_with_the_role_map(): void
    {
        $tenant = $this->seller('a', 'micro');
        $cashier = $this->member($tenant, 'admin', 'u1');
        $manager = $this->member($tenant, 'cashier', 'u2');
        $main = $this->member($tenant, 'cashier', 'u3');
        $this->fake('a', ['plan' => 'medium', 'plan_status' => 'past_due'], [
            ['user_id' => 'u1', 'pos_role' => 'cashier'], ['user_id' => 'u2', 'pos_role' => 'manager'], ['user_id' => 'u3', 'pos_role' => 'main'],
        ]);

        $this->assertTrue(app(SyncSociaMartSeller::class)->handle($tenant));

        $sub = $tenant->fresh()->subscription;
        $this->assertSame('medium', $sub->plan->slug);
        $this->assertSame(SubscriptionStatus::PastDue, $sub->status);
        $this->assertSame(['cashier', 'admin', 'owner'], [$this->roleOf($tenant, $cashier), $this->roleOf($tenant, $manager), $this->roleOf($tenant, $main)]);
    }

    public function test_a_lapsed_plan_blocks_new_things_but_not_selling(): void
    {
        $tenant = $this->seller('a', 'small');
        $this->fake('a', ['plan' => 'small', 'plan_status' => 'expired'], []);

        app(SyncSociaMartSeller::class)->handle($tenant);

        $this->assertThrows(fn () => PlanLimitService::ensureWithinLimit($tenant->fresh(), 'branches'), DomainException::class);
        $this->assertThrows(fn () => PlanLimitService::ensureWithinLimit($tenant->fresh(), 'users'), DomainException::class);
        $this->assertThrows(fn () => PlanLimitService::ensureWithinLimit($tenant->fresh(), 'products'), DomainException::class);

        // Selling is plain stock movement and does not consult the plan.
        [, $online, , $p] = $this->store('shop', 5);
        $inventory = Inventory::where('product_id', $p->id)->where('branch_id', $online->id)->first();
        app(InventoryService::class)->adjust($inventory, AdjustmentType::Sale, -1, null, null);
        $this->assertSame(4, $this->on($p, $online));
    }

    public function test_a_removed_pos_role_loses_access_and_the_owner_is_never_demoted(): void
    {
        $tenant = $this->seller('a');
        $kept = $this->member($tenant, 'admin', 'u1');
        $removed = $this->member($tenant, 'admin', 'u2');
        $owner = $tenant->owner;
        $owner->update(['sociamart_user_id' => 'u-owner']);
        $this->fake('a', ['plan' => 'small'], [['user_id' => 'u1', 'pos_role' => 'manager']]); // u2 and the owner are not listed

        app(SyncSociaMartSeller::class)->handle($tenant);

        $this->assertTrue($this->active($tenant, $kept));
        $this->assertFalse($this->active($tenant, $removed));
        $this->assertSame(3, TenantUser::where('tenant_id', $tenant->id)->count(), 'nothing is deleted');
        $this->assertTrue($this->active($tenant, $owner));
        $this->assertSame('owner', $this->roleOf($tenant, $owner));

        $this->actingAs($removed)->withSession(['sociamart_checked_at' => now()->timestamp])->get("/{$tenant->slug}/reports")->assertForbidden();
    }

    public function test_an_api_failure_keeps_the_last_known_plan_and_roles(): void
    {
        $tenant = $this->seller('a', 'medium');
        $user = $this->member($tenant, 'admin', 'u1');
        foreach ([fn () => throw new ConnectionException('down'), fn () => Http::response('', 503), fn () => Http::response(['message' => 'no'], 403)] as $failure) {
            Http::swap(new Factory);
            Http::preventStrayRequests();
            Http::fake(['sm.test/oauth/token' => $this->token(), 'sm.test/api/*' => $failure]);

            $this->assertFalse(app(SyncSociaMartSeller::class)->handle($tenant));
            $this->assertSame('medium', $tenant->fresh()->subscription->plan->slug);
            $this->assertSame(SubscriptionStatus::Active, $tenant->fresh()->subscription->status);
            $this->assertTrue($this->active($tenant, $user));
            $this->assertSame('admin', $this->roleOf($tenant, $user));
        }
    }

    public function test_an_answer_without_a_staff_list_or_with_an_unknown_plan_changes_nothing_harmful(): void
    {
        $tenant = $this->seller('a', 'medium');
        $user = $this->member($tenant, 'admin', 'u1');
        $this->fake('a', ['plan' => 'medium'], []);
        Http::swap(new Factory);
        Http::fake(['sm.test/oauth/token' => $this->token(), 'sm.test/api/pos/v1/sellers/a/plan' => Http::response(['store_slug' => 'a', 'plan' => 'medium']),
            'sm.test/api/pos/v1/sellers/a/staff' => Http::response(['store_slug' => 'a', 'staff' => null])]);

        $this->assertFalse(app(SyncSociaMartSeller::class)->handle($tenant));
        $this->assertTrue($this->active($tenant, $user));

        $this->fake('a', ['plan' => 'platinum'], [['user_id' => 'u1', 'pos_role' => 'manager']]);
        app(SyncSociaMartSeller::class)->handle($tenant);
        $this->assertSame('medium', $tenant->fresh()->subscription->plan->slug);
    }

    public function test_seller_isolation_a_foreign_answer_changes_nothing(): void
    {
        $a = $this->seller('a', 'micro');
        $b = $this->seller('b', 'small');
        $userB = $this->member($b, 'admin', 'ub');
        // SociaMart wrongly answers A's questions with B's data and an enterprise plan.
        Http::fake(['sm.test/oauth/token' => $this->token(), 'sm.test/api/pos/v1/sellers/a/*' => Http::response(['store_slug' => 'b', 'seller_id' => 'seller-b', 'plan' => 'enterprise', 'staff' => []])]);

        $this->assertFalse(app(SyncSociaMartSeller::class)->handle($a));

        $this->assertSame('micro', $a->fresh()->subscription->plan->slug);
        $this->assertSame('small', $b->fresh()->subscription->plan->slug);
        $this->assertTrue($this->active($b, $userB));
    }

    public function test_the_command_syncs_only_enabled_links_and_off_means_no_calls(): void
    {
        $a = $this->seller('a', 'micro');
        $b = $this->seller('b', 'micro');
        SociamartLink::where('tenant_id', $b->id)->update(['sync_enabled' => false]);
        $this->fake('a', ['plan' => 'small'], []);

        $this->artisan('sociamart:sync-sellers')->assertSuccessful();

        $this->assertSame('small', $a->fresh()->subscription->plan->slug);
        $this->assertSame('micro', $b->fresh()->subscription->plan->slug);
        $this->assertCount(0, $this->apiRequests('/sellers/b/'));
    }

    // ---- sign-in ----

    private function signIn(array $info)
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        $routes = [
            'sm.test/oauth/token' => $this->token(),
            'sm.test/api/oauth/userinfo' => Http::response($info + ['id' => 'u1', 'name' => 'Staff', 'email' => 'staff@example.com', 'email_verified' => true]),
            'sm.test/api/pos/v1/sellers/a/plan' => Http::response(['store_slug' => 'a', 'seller_id' => 'seller-a', 'plan' => 'small']),
            'sm.test/api/pos/v1/sellers/a/staff' => Http::response(['store_slug' => 'a', 'seller_id' => 'seller-a', 'staff' => $this->staffList]),
        ];
        Http::fake($routes);
        $location = $this->get('/auth/sociamart/redirect')->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $q);
        $flow = array_intersect_key(session()->all(), ['state' => 1, 'code_verifier' => 1]);
        Socialite::forgetDrivers();

        return $this->withSession($flow)->get('/auth/sociamart/callback?'.http_build_query(['code' => 'abc', 'state' => $q['state']]));
    }

    private array $staffList = [];

    public function test_sign_in_uses_the_api_and_a_removed_role_is_caught_without_a_seller_id_in_the_payload(): void
    {
        $tenant = $this->seller('a');
        $user = $this->member($tenant, 'admin', 'u1');
        $user->update(['email' => 'staff@example.com']);

        // Role removed on SociaMart; the sign-in payload has no seller_id and still claims a role.
        $this->staffList = [];
        $this->signIn(['pos_role' => 'manager'])->assertRedirect('/login')->assertSessionHas('sociamart_error');
        $this->assertFalse($this->active($tenant, $user));
        $this->assertGuest();
    }

    public function test_sign_in_applies_the_api_staff_list_and_plan(): void
    {
        $tenant = $this->seller('a', 'micro');
        $user = $this->member($tenant, 'cashier', 'u1');
        $user->update(['email' => 'staff@example.com']);
        $this->staffList = [['user_id' => 'u1', 'pos_role' => 'manager']];

        $this->signIn(['pos_role' => 'cashier'])->assertRedirect('/dashboard'); // payload says cashier, SociaMart's list says manager

        $this->assertSame('admin', $this->roleOf($tenant, $user));
        $this->assertSame('small', $tenant->fresh()->subscription->plan->slug);
    }

    public function test_sign_in_with_the_api_down_keeps_the_last_known_roles_and_still_works(): void
    {
        $tenant = $this->seller('a', 'micro');
        $user = $this->member($tenant, 'cashier', 'u1');
        $user->update(['email' => 'staff@example.com']);
        $this->staffList = [];
        Http::swap(new Factory);

        // Same flow, but the API answers 503: the payload must not promote the cashier.
        Http::preventStrayRequests();
        Http::fake([
            'sm.test/oauth/token' => $this->token(),
            'sm.test/api/oauth/userinfo' => Http::response(['id' => 'u1', 'name' => 'S', 'email' => 'staff@example.com', 'email_verified' => true, 'pos_role' => 'manager', 'seller_id' => 'seller-a', 'plan' => 'enterprise']),
            'sm.test/api/pos/v1/*' => Http::response('', 503),
        ]);
        $location = $this->get('/auth/sociamart/redirect')->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $q);
        $flow = array_intersect_key(session()->all(), ['state' => 1, 'code_verifier' => 1]);
        Socialite::forgetDrivers();
        $this->withSession($flow)->get('/auth/sociamart/callback?'.http_build_query(['code' => 'abc', 'state' => $q['state']]))->assertRedirect('/dashboard');

        $this->assertSame('cashier', $this->roleOf($tenant, $user));
        $this->assertSame('micro', $tenant->fresh()->subscription->plan->slug);
    }
}
