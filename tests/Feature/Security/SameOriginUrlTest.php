<?php

namespace Tests\Feature\Security;

use App\Models\User;
use App\Security\ProductionUrls;
use App\Security\SameOriginUrl;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\TestCase;

class SameOriginUrlTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_allows_pages_on_the_configured_application_host(): void
    {
        config(['app.url' => 'https://hr.example.test']);

        $this->assertTrue(SameOriginUrl::allows('https://hr.example.test/portal/quotes/AB-1'));
        $this->assertTrue(SameOriginUrl::allows('https://HR.example.test/portal'));
        $this->assertTrue(SameOriginUrl::allows('/portal/quotes/AB-1'));
    }

    public function test_rejects_other_hosts_userinfo_and_header_injection(): void
    {
        config(['app.url' => 'https://hr.example.test']);

        $this->assertFalse(SameOriginUrl::allows('https://evil.test/portal'));
        $this->assertFalse(SameOriginUrl::allows('https://hr.example.test.evil.test/portal'));
        $this->assertFalse(SameOriginUrl::allows('https://evil.test@hr.example.test/portal'));
        $this->assertFalse(SameOriginUrl::allows('https://user:secret@hr.example.test/portal'));
        $this->assertFalse(SameOriginUrl::allows("https://hr.example.test/portal\r\nLocation: https://evil.test"));
        $this->assertFalse(SameOriginUrl::allows('javascript:alert(1)'));
        $this->assertFalse(SameOriginUrl::allows('//evil.test/portal'));
        $this->assertFalse(SameOriginUrl::allows('https://hr.example.test\\@evil.test'));
        $this->assertFalse(SameOriginUrl::allows('https://hr.example.test:8443/portal'));
    }

    public function test_local_requests_may_use_the_current_host(): void
    {
        config(['app.url' => 'https://hr.example.test']);
        $this->get('/login');

        $this->assertTrue(SameOriginUrl::allows('http://localhost:8000/portal'));
        $this->assertFalse(SameOriginUrl::allows('http://localhost/portal'));
        $this->assertFalse(SameOriginUrl::allows('http://evil.test:8000/portal'));
    }

    public function test_production_does_not_trust_the_request_host(): void
    {
        $previous = $this->app['env'];
        config(['app.url' => 'https://hr.example.test']);
        $this->app['env'] = 'production';

        try {
            $this->get('http://localhost/login');

            $this->assertFalse(SameOriginUrl::allows('http://localhost/portal'));
            $this->assertTrue(SameOriginUrl::allows('https://hr.example.test/portal'));
        } finally {
            $this->app['env'] = $previous;
        }
    }

    public function test_production_links_ignore_the_request_host(): void
    {
        $previous = $this->app['env'];

        try {
            $this->app['env'] = 'production';
            config(['app.url' => 'https://hr.example.test']);
            ProductionUrls::apply();
            $this->get('http://evil.test/login');

            $this->assertSame('https://hr.example.test/login', route('login'));
        } finally {
            $this->app['env'] = $previous;
            URL::forceRootUrl(null);
            URL::forceScheme(null);
        }
    }

    public function test_opening_a_notification_ignores_an_address_on_another_host(): void
    {
        $user = User::factory()->create();
        $id = (string) Str::uuid();
        $user->notifications()->create([
            'id' => $id,
            'type' => 'App\\Notifications\\PricingFollowUpRequested',
            'data' => ['url' => 'https://evil.test/phish'],
        ]);

        $this->actingAsStaff($user)->get(route('portal.notifications.open', $id))
            ->assertRedirect(route('portal.home'));
    }
}
