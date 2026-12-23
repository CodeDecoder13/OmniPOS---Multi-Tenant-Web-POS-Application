<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_page_carries_every_security_header_and_a_csp_whose_nonce_matches_the_inline_script(): void
    {
        $response = $this->get('/login')->assertOk();

        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $this->assertStringContainsString('camera=()', $response->headers->get('Permissions-Policy'));

        $csp = $response->headers->get('Content-Security-Policy');
        $this->assertNotNull($csp);
        $this->assertStringContainsString("frame-ancestors 'none'", $csp);
        $this->assertStringContainsString("object-src 'none'", $csp);
        $this->assertStringContainsString("script-src 'self' 'nonce-", $csp);
        $this->assertStringNotContainsString("script-src 'self' 'unsafe-inline'", $csp);
        $this->assertStringContainsString('https://fonts.bunny.net', $csp);

        preg_match("/'nonce-([^']+)'/", $csp, $m);
        $this->assertNotEmpty($m[1]);
        $this->assertStringContainsString('<script nonce="'.$m[1].'">', $response->getContent(), 'the inline dark-mode script carries the nonce');
        $this->assertStringContainsString('nonce="'.$m[1].'"', $response->getContent());
    }

    public function test_the_tidy_ups_form_action_no_x_powered_by_no_interest_cohort_and_a_safe_env_example(): void
    {
        config(['sociamart.base_url' => 'https://sociamart.com']);

        $response = $this->get('/login')->assertOk();

        $this->assertNull($response->headers->get('X-Powered-By'));
        $this->assertStringNotContainsString('interest-cohort', $response->headers->get('Permissions-Policy'));
        $this->assertStringContainsString(
            "form-action 'self' https://sociamart.com https://*.sociamart.com",
            $response->headers->get('Content-Security-Policy')
        );

        $this->assertMatchesRegularExpression('/^APP_DEBUG=false\s*$/m', file_get_contents(base_path('.env.example')));
    }

    public function test_a_malformed_sociamart_host_adds_nothing_to_form_action(): void
    {
        config(['sociamart.base_url' => 'https://evil.com *.other.com;']);

        $csp = $this->get('/login')->assertOk()->headers->get('Content-Security-Policy');

        $this->assertStringContainsString("form-action 'self'", $csp);
        $this->assertStringNotContainsString('evil.com', $csp);
        $this->assertStringNotContainsString('other.com', $csp);
    }

    public function test_the_nonce_changes_on_every_request(): void
    {
        $a = $this->get('/login')->headers->get('Content-Security-Policy');
        $b = $this->get('/login')->headers->get('Content-Security-Policy');

        $this->assertNotSame($a, $b);
    }

    public function test_hsts_is_sent_only_over_https(): void
    {
        $this->assertNull($this->get('/login')->headers->get('Strict-Transport-Security'));
        $this->assertSame('max-age=31536000', $this->get('https://localhost/login')->headers->get('Strict-Transport-Security'));
    }

    public function test_the_health_check_and_json_responses_get_the_basics_but_no_csp(): void
    {
        $up = $this->get('/up')->assertOk();
        $up->assertHeader('X-Content-Type-Options', 'nosniff');

        $json = $this->getJson('/no-such-page')->assertNotFound();
        $json->assertHeader('X-Frame-Options', 'DENY');
        $this->assertNull($json->headers->get('Content-Security-Policy'));
    }

    public function test_report_only_mode_does_not_enforce_and_off_turns_the_csp_off(): void
    {
        config(['security.csp' => 'report-only']);
        $r = $this->get('/login');
        $this->assertNull($r->headers->get('Content-Security-Policy'));
        $this->assertNotNull($r->headers->get('Content-Security-Policy-Report-Only'));

        config(['security.csp' => 'off']);
        $r = $this->get('/login');
        $this->assertNull($r->headers->get('Content-Security-Policy'));
        $this->assertNull($r->headers->get('Content-Security-Policy-Report-Only'));
        $r->assertHeader('X-Frame-Options', 'DENY');

        config(['security.headers' => false]);
        $this->assertNull($this->get('/login')->headers->get('X-Frame-Options'));
    }
}
