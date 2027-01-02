<?php

namespace Tests\Feature\Settings;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** SMART-63: a POS user picks one of three colour palettes; it is saved on their account. */
class PaletteTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_users_default_to_sociamart_green(): void
    {
        $this->assertSame('green', User::factory()->create()->fresh()->color_palette);
    }

    public function test_user_can_pick_each_palette_and_it_is_saved(): void
    {
        $user = User::factory()->create();

        foreach (['green-dark', 'brown', 'green'] as $palette) {
            $this->actingAs($user)->patch('/settings/palette', ['palette' => $palette])->assertSessionHasNoErrors();
            $this->assertSame($palette, $user->fresh()->color_palette);
        }
    }

    public function test_unknown_palette_is_rejected_and_nothing_changes(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->patch('/settings/palette', ['palette' => 'hot-pink'])->assertSessionHasErrors('palette');
        $this->actingAs($user)->patch('/settings/palette', [])->assertSessionHasErrors('palette');
        $this->assertSame('green', $user->fresh()->color_palette);
    }

    public function test_guests_cannot_change_a_palette(): void
    {
        $this->patch('/settings/palette', ['palette' => 'brown'])->assertRedirect('/login');
    }

    public function test_saved_palette_is_applied_after_logout_and_login(): void
    {
        $user = User::factory()->create(['color_palette' => 'brown']);

        $this->actingAs($user)->get('/settings/appearance')->assertSee('data-palette="brown"', false);

        auth()->logout();
        $this->flushSession();

        $this->actingAs($user->fresh())->get('/settings/appearance')->assertSee('data-palette="brown"', false);
    }

    public function test_login_page_follows_the_last_palette_used_in_this_browser_and_defaults_to_green(): void
    {
        $this->get('/login')->assertSee('data-palette="green"', false);
        $this->withUnencryptedCookie('palette', 'green-dark')->get('/login')->assertSee('data-palette="green-dark"', false);
        $this->withUnencryptedCookie('palette', 'nonsense')->get('/login')->assertSee('data-palette="green"', false);
    }

    public function test_choosing_a_palette_sets_the_cookie_for_the_login_page(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->patch('/settings/palette', ['palette' => 'brown'])->assertCookie('palette', 'brown', false);
    }
}
