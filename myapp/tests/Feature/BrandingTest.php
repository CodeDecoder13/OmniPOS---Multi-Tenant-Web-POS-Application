<?php

namespace Tests\Feature;

use App\Mail\TenantActivatedMail;
use App\Models\Tenant;
use App\Models\Tenant\Order;
use App\Models\User;
use App\Notifications\SociaMartSyncAlertNotification;
use App\Notifications\WelcomeNotification;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** The product is SociaMart POS; OmniPOS may appear only as the footer credit. */
class BrandingTest extends TestCase
{
    use RefreshDatabase;

    private function assertOnlyTheCreditMentionsOmniPos(string $rendered, string $what): void
    {
        $stripped = str_replace(config('brand.footer_credit'), '', $rendered);

        $this->assertDoesNotMatchRegularExpression('/omni\s?pos/i', $stripped, "{$what} mentions the old product name");
    }

    public function test_brand_props_are_shared_with_every_page(): void
    {
        config(['sociamart.enabled' => true]);

        $this->get('/login')->assertInertia(fn (Assert $page) => $page
            ->where('brand.name', 'SociaMart POS')
            ->where('brand.company', 'SociaMart')
            ->where('brand.footerCredit', 'OmniPOS, an in-house product of SociaMart')
            ->where('brand.signInUrl', '/auth/sociamart/redirect')
            ->has('brand.supportEmail')
            ->has('brand.domain')
            ->has('brand.tagline'));

        config(['sociamart.enabled' => false]);
        $this->get('/login')->assertInertia(fn (Assert $page) => $page->where('brand.signInUrl', '/login'));
    }

    public function test_pricing_shows_the_four_sociamart_plans_with_their_limits(): void
    {
        $this->seed(PlanSeeder::class);

        $this->get('/pricing')->assertInertia(fn (Assert $page) => $page
            ->component('Pricing')
            ->has('plans', 4)
            ->where('plans.0.slug', 'micro')->where('plans.0.max_branches', 1)->where('plans.0.max_users', 2)->where('plans.0.max_products', 100)
            ->where('plans.1.slug', 'small')->where('plans.1.max_branches', 2)->where('plans.1.max_users', 4)->where('plans.1.max_products', 500)
            ->where('plans.2.slug', 'medium')->where('plans.2.max_branches', 5)->where('plans.2.max_users', 11)->where('plans.2.max_products', 5000)
            ->where('plans.3.slug', 'enterprise')->where('plans.3.max_branches', null)->where('plans.3.max_users', null)->where('plans.3.max_products', null));
    }

    public function test_public_pages_never_show_the_old_name_outside_the_footer_credit(): void
    {
        $this->seed(PlanSeeder::class);

        foreach (['/', '/features', '/pricing', '/how-it-works', '/about', '/terms', '/privacy', '/login', '/forgot-password'] as $url) {
            $this->assertOnlyTheCreditMentionsOmniPos($this->get($url)->assertOk()->getContent(), $url);
        }
    }

    public function test_emails_carry_the_brand_and_the_footer_credit(): void
    {
        $tenant = new Tenant(['name' => 'Corner Shop']);
        $owner = new User(['name' => 'Owner', 'email' => 'o@example.com']);

        $renders = [
            'tenant mail' => (new TenantActivatedMail($tenant, $owner))->render(),
            'welcome mail' => (string) (new WelcomeNotification('Corner Shop'))->toMail($owner)->render(),
            'health alert mail' => (string) (new SociaMartSyncAlertNotification('Corner Shop', 'corner', ['orders are stale']))->toMail($owner)->render(),
        ];

        foreach ($renders as $what => $html) {
            $this->assertStringContainsString('SociaMart POS', $html, $what);
            $this->assertStringContainsString(config('brand.footer_credit'), $html, "{$what} has no footer credit");
            $this->assertOnlyTheCreditMentionsOmniPos($html, $what);
        }
    }

    public function test_receipt_and_report_templates_carry_the_footer_credit(): void
    {
        $tenant = new Tenant(['name' => 'Corner Shop']);
        $order = new Order(['order_number' => 'ORD-1', 'subtotal' => 100, 'total' => 100, 'tax_amount' => 0, 'discount_amount' => 0]);
        $order->created_at = now();
        $order->setRelation('items', collect())->setRelation('payments', collect())->setRelation('customer', null)->setRelation('creator', null);

        $html = View::make('receipts.thermal', ['tenant' => $tenant, 'order' => $order])->render();

        $this->assertStringContainsString(config('brand.footer_credit'), $html);
        $this->assertOnlyTheCreditMentionsOmniPos($html, 'thermal receipt');
    }

    public function test_sitemap_and_robots_use_the_new_domain_and_no_source_file_names_the_old_product(): void
    {
        foreach (['sitemap.xml', 'robots.txt'] as $file) {
            $content = File::get(public_path($file));

            $this->assertStringContainsString(config('brand.domain'), $content, $file);
            $this->assertStringNotContainsString('omnipos', strtolower($content), $file);
        }

        // Vue pages, components, layouts, blade views and public assets read the name from config/brand.php.
        $roots = [resource_path('views'), resource_path('css'), resource_path('js/pages'), resource_path('js/components'), resource_path('js/layouts'), resource_path('js/composables'), resource_path('js/lang')];
        $files = collect($roots)->flatMap(fn ($dir) => File::allFiles($dir))->merge(
            collect(['svg', 'xml', 'txt', 'html'])->flatMap(fn ($ext) => File::glob(public_path("*.{$ext}")))->map(fn ($path) => new \SplFileInfo($path)),
        );

        foreach ($files as $file) {
            $this->assertDoesNotMatchRegularExpression('/omni\s?pos/i', File::get($file->getPathname()), $file->getPathname());
        }
    }
}
