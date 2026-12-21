<?php

namespace Tests\Feature\Http\Middleware;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class SecurityHeadersTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_pages_forbid_framing_sniffing_and_scripts_without_a_nonce(): void
    {
        $response = $this->get(route('login'));

        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Permitted-Cross-Domain-Policies', 'none');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeaderMissing('Strict-Transport-Security');
        $this->assertStringContainsString("frame-ancestors 'none'", $response->headers->get('Content-Security-Policy'));
        // Pages may frame only their own documents (the KYB viewer); no other site may frame them.
        $this->assertStringContainsString("frame-src 'self' blob:", $response->headers->get('Content-Security-Policy'));
        $this->assertStringNotContainsString('upgrade-insecure-requests', (string) $response->headers->get('Content-Security-Policy'));
        $this->assertMatchesRegularExpression("/script-src 'self' 'nonce-[A-Za-z0-9]+'/", $response->headers->get('Content-Security-Policy'));
    }

    public function test_inline_styles_carry_the_nonce_from_the_policy(): void
    {
        $response = $this->get(route('login'));

        preg_match("/style-src 'self' 'nonce-([A-Za-z0-9]+)'/", $response->headers->get('Content-Security-Policy'), $matches);
        $response->assertSee('<style nonce="'.$matches[1].'">', false);
    }

    public function test_https_requests_receive_strict_transport_security(): void
    {
        $response = $this->get('https://localhost/login');

        $response->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        $this->assertStringContainsString('upgrade-insecure-requests', (string) $response->headers->get('Content-Security-Policy'));
    }

    public function test_signed_in_pages_are_not_stored_by_browsers(): void
    {
        $response = $this->actingAsStaff(User::factory()->create())->get(route('portal.home'));

        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }
}
