<?php

namespace Tests\Feature\Auth;

use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        config([
            'sociamart.enabled' => true, 'sociamart.base_url' => 'https://sm.test',
            'sociamart.client_id' => 'cid', 'sociamart.client_secret' => 'sec',
            'sociamart.redirect' => 'http://localhost/auth/sociamart/callback',
        ]);
    }

    private function fakeSociaMart(array $info): void
    {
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
        $this->smCallback()->assertRedirect('/dashboard');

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

        $this->smCallback()->assertRedirect('/dashboard');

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

        $this->smCallback()->assertRedirect('/dashboard');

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
}
