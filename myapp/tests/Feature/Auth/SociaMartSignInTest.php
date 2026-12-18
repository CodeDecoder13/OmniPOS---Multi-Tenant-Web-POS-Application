<?php

namespace Tests\Feature\Auth;

use App\Models\Plan;
use App\Models\Role;
use App\Models\SociamartLink;
use App\Models\Tenant;
use App\Models\Tenant\Category;
use App\Models\Tenant\Promotion;
use App\Models\TenantSubscription;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\Central\ProvisionSociaMartStore;
use App\Services\Tenant\PromotionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Laravel\Socialite\Facades\Socialite;
use Tests\TestCase;

class SociaMartSignInTest extends TestCase
{
    use RefreshDatabase;

    private array $flow = [];

    protected function setUp(): void
    {
        parent::setUp();
        Plan::create(['name' => 'Free', 'slug' => 'free', 'price' => 0, 'features' => [], 'max_branches' => 1, 'max_users' => 3, 'max_products' => 100]);
        config([
            'sociamart.enabled' => true, 'sociamart.base_url' => 'https://sm.test',
            'sociamart.client_id' => 'cid', 'sociamart.client_secret' => 'sec',
            'sociamart.redirect' => 'http://localhost/auth/sociamart/callback',
        ]);
    }

    private function fakeSociaMart(array $info): void
    {
        Http::swap(new Factory); // a second fake in one test would never win over the first
        Http::fake([
            'sm.test/oauth/token' => Http::response(['access_token' => 'tok', 'token_type' => 'Bearer']),
            'sm.test/api/oauth/userinfo' => Http::response($info + ['id' => 'sm-1', 'name' => 'Ana', 'email' => 'ana@example.com', 'email_verified' => true, 'pos_role' => 'manager']),
        ]);
    }

    /** Starts the flow (stores state and PKCE verifier in the session) and returns the state. */
    private function begin(): string
    {
        $location = $this->get('/auth/sociamart/redirect')->assertRedirect()->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $q);

        $this->assertStringStartsWith('https://sm.test/oauth/authorize', $location);
        $this->assertSame('S256', $q['code_challenge_method']);
        $this->assertSame('cid', $q['client_id']);

        $this->flow = array_intersect_key(session()->all(), ['state' => 1, 'code_verifier' => 1]);

        return $q['state'];
    }

    private function smCallback(array $info = [], ?string $state = null)
    {
        $this->fakeSociaMart($info);
        $state ??= $this->begin();

        // The test app is reused across requests: drop the cached driver and carry the session over by hand.
        Socialite::forgetDrivers();

        return $this->withSession($this->flow)->get('/auth/sociamart/callback?'.http_build_query(['code' => 'abc', 'state' => $state]));
    }

    public function test_callback_creates_a_verified_user_and_signs_in(): void
    {
        $this->smCallback(['pos_role' => 'main'])->assertRedirectContains('/setup');

        $user = User::where('sociamart_user_id', 'sm-1')->firstOrFail();
        $this->assertSame('ana@example.com', $user->email);
        $this->assertNull($user->password);
        $this->assertTrue($user->hasVerifiedEmail());
        $this->assertAuthenticatedAs($user);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/oauth/token') && $r['code_verifier'] !== '');
    }

    public function test_existing_sociamart_id_signs_in_even_if_email_changed(): void
    {
        $user = User::factory()->create(['email' => 'old@example.com', 'sociamart_user_id' => 'sm-1']);

        $this->smCallback(['pos_role' => 'main'])->assertRedirectContains('/setup');

        $this->assertAuthenticatedAs($user);
        $this->assertSame(1, User::count());
    }

    public function test_unverified_email_is_never_linked_or_signed_in(): void
    {
        $user = User::factory()->create(['email' => 'ana@example.com']);

        $this->smCallback(['email_verified' => false])->assertRedirect('/login')->assertSessionHas('sociamart_error');

        $this->assertGuest();
        $this->assertNull($user->fresh()->sociamart_user_id);
        $this->assertSame(1, User::count());
    }

    public function test_password_account_needs_the_password_before_it_is_linked(): void
    {
        $user = User::factory()->create(['email' => 'ana@example.com']);

        $this->smCallback()->assertRedirect(route('sociamart.link'));
        $this->assertGuest();
        $this->assertNull($user->fresh()->sociamart_user_id);

        $this->withSession(session()->all())->post('/auth/sociamart/link', ['password' => 'wrong'])->assertSessionHasErrors('password');
        $this->assertNull($user->fresh()->sociamart_user_id);

        $this->withSession(session()->all())->post('/auth/sociamart/link', ['password' => 'password'])->assertRedirect('/dashboard');
        $this->assertSame('sm-1', $user->fresh()->sociamart_user_id);
        $this->assertAuthenticatedAs($user);
    }

    public function test_link_confirmation_needs_a_pending_request(): void
    {
        User::factory()->create(['email' => 'ana@example.com']);

        $this->post('/auth/sociamart/link', ['password' => 'password'])->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_signed_in_owner_links_their_own_account(): void
    {
        $user = User::factory()->create(['email' => 'other@example.com']);

        $this->actingAs($user);
        $this->smCallback()->assertRedirect('/dashboard');

        $this->assertSame('sm-1', $user->fresh()->sociamart_user_id);
    }

    public function test_linking_while_signed_in_does_not_verify_an_unproven_email(): void
    {
        $user = User::factory()->unverified()->create(['email' => 'victim@example.com']);

        $this->actingAs($user);
        $this->smCallback()->assertRedirect('/dashboard');

        $this->assertSame('sm-1', $user->fresh()->sociamart_user_id);
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_wrong_state_is_rejected(): void
    {
        $this->begin();

        $this->smCallback(state: 'forged')->assertRedirect('/login')->assertSessionHas('sociamart_error');

        $this->assertGuest();
        $this->assertSame(0, User::count());
    }

    public function test_denied_access_shows_an_error_on_the_login_page(): void
    {
        $this->get('/auth/sociamart/callback?error=access_denied')->assertRedirect('/login');

        $this->get('/login')->assertInertia(fn ($p) => $p->where('sociamartError', 'SociaMart did not allow the sign-in. Please try again.'));
        $this->assertGuest();
    }

    public function test_token_failure_shows_an_error(): void
    {
        $state = $this->begin();
        Http::fake(['sm.test/oauth/token' => Http::response(['error' => 'invalid_grant'], 400)]);

        $this->get('/auth/sociamart/callback?code=x&state='.$state)->assertRedirect('/login')->assertSessionHas('sociamart_error');
        $this->assertGuest();
    }

    public function test_flag_off_hides_routes_and_button(): void
    {
        config(['sociamart.enabled' => false]);

        $this->get('/auth/sociamart/redirect')->assertNotFound();
        $this->get('/auth/sociamart/callback')->assertNotFound();
        $this->get('/auth/sociamart/link')->assertNotFound();
        $this->post('/auth/sociamart/link')->assertNotFound();
        $this->get('/login')->assertOk()->assertInertia(fn ($p) => $p->where('sociamartEnabled', false));

        $user = User::factory()->create();
        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_google_routes_are_gone(): void
    {
        $this->get('/auth/google/redirect')->assertNotFound();
        $this->get('/auth/google/callback')->assertNotFound();
        $this->assertNull(config('services.google'));
    }

    public function test_google_only_user_keeps_their_store_through_sociamart(): void
    {
        $user = User::factory()->create(['email' => 'ana@example.com', 'password' => null, 'google_id' => 'g-1']);
        $tenant = Tenant::create(['id' => fake()->uuid(), 'name' => 'Ana Shop', 'slug' => 'ana-shop', 'business_type' => 'retail', 'owner_id' => $user->id]);
        $role = Role::create(['tenant_id' => $tenant->id, 'name' => 'Owner', 'slug' => 'owner', 'is_system' => true]);
        $user->tenants()->attach($tenant->id, ['role_id' => $role->id]);

        $this->smCallback()->assertRedirect('/dashboard');

        $fresh = $user->fresh();
        $this->assertAuthenticatedAs($fresh);
        $this->assertSame('sm-1', $fresh->sociamart_user_id);
        $this->assertNull($fresh->google_id);
        $this->assertSame(1, User::count());
        $this->assertSame($tenant->id, $fresh->tenants()->first()->id);
    }

    public function test_unverified_omnipos_account_loses_its_password_when_linked(): void
    {
        $user = User::factory()->unverified()->create(['email' => 'ana@example.com', 'remember_token' => 'pre-hijack']);

        $this->smCallback(['pos_role' => 'main'])->assertRedirectContains('/setup');

        $fresh = $user->fresh();
        $this->assertNull($fresh->password);
        $this->assertNotSame('pre-hijack', $fresh->remember_token);
        $this->assertTrue($fresh->hasVerifiedEmail());
        $this->assertSame('sm-1', $fresh->sociamart_user_id);
    }

    public function test_email_of_a_user_linked_to_another_sociamart_account_is_not_taken_over(): void
    {
        $victim = User::factory()->create(['email' => 'ana@example.com', 'sociamart_user_id' => 'sm-other']);

        $this->smCallback()->assertRedirect('/login')->assertSessionHas('sociamart_error');

        $this->assertGuest();
        $this->assertSame('sm-other', $victim->fresh()->sociamart_user_id);
    }

    // --- Step 4: store provisioning ---

    private function mainCallback(array $info = [])
    {
        return $this->smCallback($info + ['pos_role' => 'main', 'store_name' => 'Ana Bakery']);
    }

    public function test_new_main_account_gets_a_working_store_and_lands_on_setup(): void
    {
        $this->mainCallback()->assertRedirect('/ana-bakery/setup');

        $user = User::where('sociamart_user_id', 'sm-1')->firstOrFail();
        $tenant = Tenant::where('slug', 'ana-bakery')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('user:sm-1', $tenant->sociamart_seller_id);
        $this->assertSame($user->id, $tenant->owner_id);
        $this->assertSame(4, Role::where('tenant_id', $tenant->id)->where('is_system', true)->count());
        $this->assertSame('owner', TenantUser::where('user_id', $user->id)->first()->role->slug);
        $this->assertSame('micro', $tenant->subscription->plan->slug);
        $this->assertSame(3, Promotion::where('tenant_id', $tenant->id)->count());
        $this->assertTrue(Category::where('tenant_id', $tenant->id)->exists());
        $this->assertSame($tenant->id, SociamartLink::where('sociamart_seller_id', 'user:sm-1')->value('tenant_id'));

        $this->get('/ana-bakery/setup')->assertOk();
    }

    public function test_seller_id_from_sociamart_is_used_when_given(): void
    {
        $this->mainCallback(['seller_id' => 'seller-9']);

        $this->assertSame('seller-9', Tenant::firstOrFail()->sociamart_seller_id);
    }

    public function test_reserved_and_clashing_store_names_get_safe_slugs(): void
    {
        foreach (['Admin', 'Setup', 'API'] as $i => $name) {
            $this->provision($name, "r-$i");
        }
        $this->assertEqualsCanonicalizing(['admin-business', 'setup-business', 'api-business'], Tenant::pluck('slug')->all());

        $this->provision('Cafe', 'c-1');
        $this->provision('Cafe', 'c-2');
        $this->provision('Cafe', 'c-3');
        $this->assertEqualsCanonicalizing(['cafe', 'cafe-1', 'cafe-2'], Tenant::whereIn('sociamart_seller_id', ['c-1', 'c-2', 'c-3'])->pluck('slug')->all());
    }

    private function provision(string $name, string $seller): Tenant
    {
        return app(ProvisionSociaMartStore::class)->handle(User::factory()->create(), $seller, $name);
    }

    public function test_second_sign_in_never_creates_a_second_store(): void
    {
        $this->mainCallback()->assertRedirect('/ana-bakery/setup');
        auth()->logout();
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->mainCallback(['store_name' => 'Renamed'])->assertRedirect('/dashboard');

        $this->assertSame(1, Tenant::count());
        $this->assertSame(1, SociamartLink::count());
        $this->assertSame('ana-bakery', Tenant::first()->slug);
    }

    public function test_provisioning_the_same_seller_twice_returns_the_same_store(): void
    {
        $user = User::factory()->create();
        $service = app(ProvisionSociaMartStore::class);

        $a = $service->handle($user, 'sm-1', 'One');
        $b = $service->handle($user, 'sm-1', 'Two');

        $this->assertSame($a->id, $b->id);
        $this->assertSame(1, Tenant::count());
    }

    public function test_cashier_and_manager_without_a_store_cannot_create_one(): void
    {
        foreach (['cashier', 'manager', null] as $role) {
            $this->smCallback(['pos_role' => $role])->assertRedirect('/login')->assertSessionHas('sociamart_error');
            $this->assertGuest();
        }

        $this->assertSame(0, Tenant::count());
        $this->assertSame(0, SociamartLink::count());
    }

    public function test_staff_with_a_store_membership_signs_in_normally(): void
    {
        $owner = User::factory()->create();
        $tenant = $this->provisionFor($owner, 'owner-seller');
        $staff = User::factory()->create(['sociamart_user_id' => 'sm-1']);
        $role = Role::where('tenant_id', $tenant->id)->where('slug', 'cashier')->firstOrFail();
        $staff->tenants()->attach($tenant->id, ['role_id' => $role->id]);

        $this->smCallback(['pos_role' => 'cashier'])->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs($staff);
        $this->assertSame(1, Tenant::count());
    }

    private function provisionFor(User $user, string $seller): Tenant
    {
        return app(ProvisionSociaMartStore::class)->handle($user, $seller, 'Store '.$seller);
    }

    public function test_failed_provisioning_rolls_everything_back(): void
    {
        $this->mock(PromotionService::class, fn ($m) => $m->shouldReceive('seedPresetDiscounts')->andThrow(new \RuntimeException('boom')));

        try {
            app(ProvisionSociaMartStore::class)->handle(User::factory()->create(), 'sm-1', 'Doomed');
            $this->fail('expected failure');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        foreach ([Tenant::class, Role::class, TenantUser::class, TenantSubscription::class, SociamartLink::class, Category::class] as $model) {
            $this->assertSame(0, $model::count(), $model);
        }
    }

    public function test_another_sellers_sign_in_never_touches_an_existing_store(): void
    {
        $this->mainCallback(['store_name' => 'Shop A'])->assertRedirect('/shop-a/setup');
        $a = Tenant::where('slug', 'shop-a')->firstOrFail();
        $before = [Role::where('tenant_id', $a->id)->count(), Category::where('tenant_id', $a->id)->count(), $a->fresh()->toArray(), TenantUser::where('tenant_id', $a->id)->count()];
        auth()->logout();
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        $this->mainCallback(['id' => 'sm-2', 'email' => 'bo@example.com', 'name' => 'Bo', 'store_name' => 'Shop A'])->assertRedirect('/shop-a-1/setup');

        $b = Tenant::where('sociamart_seller_id', 'user:sm-2')->firstOrFail();
        $this->assertNotSame($a->id, $b->id);
        $this->assertSame(User::where('sociamart_user_id', 'sm-2')->value('id'), $b->owner_id);
        $this->assertSame($before, [Role::where('tenant_id', $a->id)->count(), Category::where('tenant_id', $a->id)->count(), $a->fresh()->toArray(), TenantUser::where('tenant_id', $a->id)->count()]);
        $this->assertFalse(User::where('sociamart_user_id', 'sm-2')->first()->tenants->contains($a));
        $this->assertSame(['user:sm-1'], SociamartLink::where('tenant_id', $a->id)->pluck('sociamart_seller_id')->all());
    }

    public function test_a_different_account_for_an_existing_seller_does_not_get_that_store(): void
    {
        $this->mainCallback(['seller_id' => 'seller-1'])->assertRedirect('/ana-bakery/setup');
        auth()->logout();
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        $this->mainCallback(['id' => 'sm-2', 'email' => 'bo@example.com', 'seller_id' => 'seller-1'])->assertRedirect('/login')->assertSessionHas('sociamart_error');

        $this->assertGuest();
        $this->assertSame(1, TenantUser::count());
    }

    public function test_very_long_store_name_still_provisions(): void
    {
        $this->mainCallback(['store_name' => str_repeat('Long Store Name ', 30)])->assertRedirectContains('/setup');

        $tenant = Tenant::firstOrFail();
        $this->assertLessThanOrEqual(255, strlen($tenant->name));
        $this->assertLessThanOrEqual(200, strlen($tenant->slug));
    }

    public function test_new_store_goes_to_setup_even_with_an_intended_url(): void
    {
        $this->withSession(['url.intended' => 'http://localhost/settings/profile']);

        $this->mainCallback()->assertRedirect('/ana-bakery/setup');
    }
}
