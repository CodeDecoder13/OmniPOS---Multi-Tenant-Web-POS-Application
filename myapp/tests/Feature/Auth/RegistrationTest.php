<?php

namespace Tests\Feature\Auth;

use App\Actions\Fortify\CreateNewUser;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Stores come from SociaMart now: /register is closed and can neither create a user nor pick a plan. */
class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    private function signUpAttempt(): array
    {
        return [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'store_name' => 'Test Store',
            'business_type' => 'grocery',
            'plan' => 'medium',
            'promo_code' => 'ANYTHING',
        ];
    }

    public function test_register_sends_people_to_sociamart_sign_in_when_the_link_is_on(): void
    {
        config(['sociamart.enabled' => true]);

        $this->get('/register')->assertRedirect(route('sociamart.redirect'));
        $this->get('/register?plan=medium&billing=annual')->assertRedirect(route('sociamart.redirect'));
    }

    public function test_register_goes_to_the_login_page_with_a_message_when_the_link_is_off(): void
    {
        config(['sociamart.enabled' => false]);

        $this->get('/register')->assertRedirect(route('login'))->assertSessionHas('status');
        $this->followingRedirects()->get('/register')->assertOk();
    }

    public function test_posting_to_register_creates_no_user_store_or_plan_either_way(): void
    {
        $this->seed(PlanSeeder::class);

        foreach ([true, false] as $enabled) {
            config(['sociamart.enabled' => $enabled]);

            $this->post('/register', $this->signUpAttempt())->assertRedirect();
        }

        $this->assertGuest();
        $this->assertSame(0, User::count());
        $this->assertSame(0, Tenant::count());
        $this->assertSame(0, TenantSubscription::count());
    }

    public function test_the_old_promo_code_check_is_gone_and_no_route_takes_a_plan_choice(): void
    {
        $this->postJson('/promo-codes/validate', ['code' => 'X', 'plan' => 'medium'])->assertNotFound();
        $this->assertFalse(Route::has('register.store'));
    }

    public function test_the_create_new_user_action_still_works_for_internal_use(): void
    {
        $this->seed(PlanSeeder::class);

        $user = app(CreateNewUser::class)->create(['plan' => 'micro', 'promo_code' => null] + $this->signUpAttempt());

        $this->assertDatabaseHas('users', ['email' => 'test@example.com']);
        $this->assertSame('micro', $user->tenants()->first()->subscription->plan->slug);
    }
}
