<?php

namespace Tests\Feature\Http\Controllers\Auth;

use App\Auth\TrustedDevices;
use App\Auth\TwoFactor;
use App\Models\AuditLog;
use App\Models\TrustedDevice;
use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class TrustedDeviceLoginTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_challenge_page_offers_to_trust_the_browser(): void
    {
        $user = User::factory()->create();

        $response = $this->withPendingLogin($user)->get(route('two-factor.challenge'));

        $response->assertSeeText('Trust this browser');
        $response->assertSeeText('30 days');
    }

    public function test_office_network_offers_the_longer_trust_period(): void
    {
        config(['hr.auth.office_ips' => ['203.0.113.10']]);
        $user = User::factory()->create();

        $response = $this->withPendingLogin($user)
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->get(route('two-factor.challenge'));

        $response->assertSeeText('90 days');
        $response->assertSeeText('This office network renews that on each visit');
    }

    public function test_trusted_browser_skips_the_authenticator_until_it_expires(): void
    {
        $this->freezeTime();
        $user = User::factory()->create(['email' => 'sam.carter@example.com']);
        $plain = $this->rememberBrowser($user);

        $this->assertDatabaseMissing('trusted_devices', ['token_hash' => $plain]);
        $this->assertSame(hash('sha256', $plain), TrustedDevice::query()->sole()->token_hash);
        $this->assertSame(now()->addDays(30)->getTimestamp(), TrustedDevice::query()->sole()->expires_at->getTimestamp());

        $this->post(route('logout'));
        $this->travelTo(now()->addDays(29));

        $response = $this->withCookie('hrms_device', $plain)->post(route('login'), [
            'email' => 'sam.carter@example.com',
            'password' => 'password',
        ]);

        $response->assertRedirectToRoute('hr.index');
        $this->assertAuthenticatedAs($user);
        $this->get(route('hr.index'))->assertOk();
        $entry = AuditLog::query()->where('action', 'login_succeeded')->latest('id')->first();
        $this->assertInstanceOf(AuditLog::class, $entry);
        $this->assertSame('trusted_device', $entry->context['method'] ?? null);

        $this->post(route('logout'));
        $this->travelTo(now()->addDays(2));

        $expired = $this->withCookie('hrms_device', $plain)->post(route('login'), [
            'email' => 'sam.carter@example.com',
            'password' => 'password',
        ]);

        $expired->assertRedirectToRoute('two-factor.challenge');
        $this->assertGuest();
    }

    public function test_unchecked_browser_is_not_remembered(): void
    {
        $user = User::factory()->create();

        $response = $this->withPendingLogin($user)->post(route('two-factor.challenge'), [
            'code' => $this->currentCode(),
        ]);

        $response->assertRedirectToRoute('hr.index');
        $response->assertCookieMissing('hrms_device');
        $this->assertSame(0, TrustedDevice::query()->count());
    }

    public function test_invalid_trust_choice_is_rejected(): void
    {
        $user = User::factory()->create();

        $response = $this->withPendingLogin($user)->post(route('two-factor.challenge'), [
            'code' => $this->currentCode(),
            'trust_device' => 'nope',
        ]);

        $response->assertSessionHasErrors(['trust_device' => 'Choose whether to trust this browser.']);
        $this->assertGuest();
        $this->assertSame(0, TrustedDevice::query()->count());
    }

    public function test_cookie_without_the_password_does_not_sign_in(): void
    {
        $user = User::factory()->create();
        $plain = $this->rememberBrowser($user);
        $this->post(route('logout'));

        $response = $this->withCookie('hrms_device', $plain)->get(route('hr.index'));

        $response->assertRedirectToRoute('login');
        $this->assertGuest();
    }

    public function test_wrong_password_does_not_renew_the_browser(): void
    {
        $this->freezeTime();
        $user = User::factory()->create(['email' => 'sam.carter@example.com']);
        $plain = $this->rememberBrowser($user);
        $expiresAt = TrustedDevice::query()->sole()->expires_at->getTimestamp();
        $this->post(route('logout'));
        $this->travel(10)->days();

        $response = $this->withCookie('hrms_device', $plain)->post(route('login'), [
            'email' => 'sam.carter@example.com',
            'password' => 'wrong-password',
        ]);

        $response->assertSessionHasErrors(['email' => 'The email or password is incorrect.']);
        $this->assertGuest();
        $this->assertSame($expiresAt, TrustedDevice::query()->sole()->expires_at->getTimestamp());
        $this->assertNull(TrustedDevice::query()->sole()->last_used_at);
    }

    public function test_another_persons_browser_still_asks_for_the_authenticator(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create(['email' => 'other.person@example.com']);
        $plain = $this->rememberBrowser($owner);
        $this->post(route('logout'));

        $response = $this->withCookie('hrms_device', $plain)->post(route('login'), [
            'email' => 'other.person@example.com',
            'password' => 'password',
        ]);

        $response->assertRedirectToRoute('two-factor.challenge');
        $this->assertGuest();
        $this->assertSame($other->id, session('auth.pending_user_id'));
    }

    public function test_tampered_cookie_still_asks_for_the_authenticator(): void
    {
        $user = User::factory()->create(['email' => 'sam.carter@example.com']);
        $plain = $this->rememberBrowser($user);
        $this->post(route('logout'));
        $tampered = substr($plain, 0, -1).(substr($plain, -1) === 'a' ? 'b' : 'a');

        $response = $this->withCookie('hrms_device', $tampered)->post(route('login'), [
            'email' => 'sam.carter@example.com',
            'password' => 'password',
        ]);

        $response->assertRedirectToRoute('two-factor.challenge');
        $this->assertGuest();
    }

    public function test_revoked_browser_still_asks_for_the_authenticator(): void
    {
        $plain = Str::random(64);
        $user = User::factory()->create(['email' => 'sam.carter@example.com']);
        TrustedDevice::factory()->for($user)->revoked()->create([
            'token_hash' => hash('sha256', $plain),
        ]);

        $response = $this->withCookie('hrms_device', $plain)->post(route('login'), [
            'email' => 'sam.carter@example.com',
            'password' => 'password',
        ]);

        $response->assertRedirectToRoute('two-factor.challenge');
        $this->assertGuest();
    }

    public function test_deactivated_account_cannot_use_a_trusted_browser(): void
    {
        $user = User::factory()->create(['email' => 'sam.carter@example.com']);
        $plain = $this->rememberBrowser($user);
        $this->post(route('logout'));
        $user->forceFill(['is_active' => false])->save();

        $response = $this->withCookie('hrms_device', $plain)->post(route('login'), [
            'email' => 'sam.carter@example.com',
            'password' => 'password',
        ]);

        $response->assertSessionHasErrors(['email' => 'The email or password is incorrect.']);
        $this->assertGuest();
    }

    public function test_office_address_alone_does_not_skip_the_authenticator(): void
    {
        config(['hr.auth.office_ips' => ['203.0.113.10']]);
        User::factory()->create(['email' => 'sam.carter@example.com']);

        $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])->post(route('login'), [
            'email' => 'sam.carter@example.com',
            'password' => 'password',
        ]);

        $response->assertRedirectToRoute('two-factor.challenge');
        $this->assertGuest();
    }

    public function test_office_visit_renews_an_expired_trusted_browser(): void
    {
        $this->freezeTime();
        config(['hr.auth.office_ips' => ['203.0.113.10']]);
        $user = User::factory()->create(['email' => 'sam.carter@example.com']);
        $plain = $this->rememberBrowser($user);
        $this->post(route('logout'));
        $this->travelTo(now()->addDays(31));

        $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->withCookie('hrms_device', $plain)
            ->post(route('login'), [
                'email' => 'sam.carter@example.com',
                'password' => 'password',
            ]);

        $response->assertRedirectToRoute('hr.index');
        $this->assertAuthenticatedAs($user);
        $this->assertSame(now()->addDays(90)->getTimestamp(), TrustedDevice::query()->sole()->expires_at->getTimestamp());
    }

    public function test_forwarded_for_header_does_not_count_as_the_office(): void
    {
        config(['hr.auth.office_ips' => ['203.0.113.10']]);
        $user = User::factory()->create(['email' => 'sam.carter@example.com']);
        $plain = $this->rememberBrowser($user);
        $this->post(route('logout'));
        $this->travelTo(now()->addDays(31));

        $response = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.8'])
            ->withHeader('X-Forwarded-For', '203.0.113.10')
            ->withCookie('hrms_device', $plain)
            ->post(route('login'), [
                'email' => 'sam.carter@example.com',
                'password' => 'password',
            ]);

        $response->assertRedirectToRoute('two-factor.challenge');
        $this->assertGuest();
    }

    public function test_browser_trusted_at_the_office_works_from_home_until_it_expires(): void
    {
        config(['hr.auth.office_ips' => ['203.0.113.10']]);
        $user = User::factory()->create(['email' => 'sam.carter@example.com']);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10']);
        $plain = $this->rememberBrowser($user);
        $this->post(route('logout'));
        $this->travelTo(now()->addDays(10));

        $response = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.20'])
            ->withCookie('hrms_device', $plain)
            ->post(route('login'), [
                'email' => 'sam.carter@example.com',
                'password' => 'password',
            ]);

        $response->assertRedirectToRoute('hr.index');
        $this->assertAuthenticatedAs($user);
    }

    public function test_browser_older_than_a_year_asks_for_the_authenticator_even_at_the_office(): void
    {
        config(['hr.auth.office_ips' => ['203.0.113.10']]);
        $user = User::factory()->create(['email' => 'sam.carter@example.com']);
        $plain = $this->rememberBrowser($user);
        TrustedDevice::query()->sole()->forceFill([
            'created_at' => now()->subDays(366),
            'expires_at' => now()->subDay(),
        ])->save();
        $this->post(route('logout'));

        $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->withCookie('hrms_device', $plain)
            ->post(route('login'), [
                'email' => 'sam.carter@example.com',
                'password' => 'password',
            ]);

        $response->assertRedirectToRoute('two-factor.challenge');
        $this->assertGuest();
    }

    public function test_recovery_code_forgets_trusted_browsers(): void
    {
        $user = User::factory()->create(['email' => 'sam.carter@example.com']);
        $plain = $this->rememberBrowser($user);
        $this->post(route('logout'));
        $twoFactor = $this->app->make(TwoFactor::class);
        $codes = $twoFactor->generateRecoveryCodes();
        $user->forceFill(['two_factor_recovery_codes' => $twoFactor->hashRecoveryCodes($codes)])->save();

        $response = $this->withPendingLogin($user)->post(route('two-factor.challenge'), [
            'recovery_code' => $codes[0],
            'trust_device' => '1',
        ]);

        $response->assertRedirectToRoute('hr.index');
        $response->assertCookieExpired('hrms_device');
        $this->assertNotNull(TrustedDevice::query()->sole()->revoked_at);
        $this->assertSame(1, TrustedDevice::query()->count());

        $this->post(route('logout'));

        $again = $this->withCookie('hrms_device', $plain)->post(route('login'), [
            'email' => 'sam.carter@example.com',
            'password' => 'password',
        ]);

        $again->assertRedirectToRoute('two-factor.challenge');
        $this->assertGuest();
    }

    public function test_configured_lifetime_cannot_exceed_ninety_days(): void
    {
        $this->freezeTime();
        config(['hr.auth.trusted_device_days' => 9999]);
        $user = User::factory()->create();
        $this->rememberBrowser($user);

        $this->assertSame(now()->addDays(90)->getTimestamp(), TrustedDevice::query()->sole()->expires_at->getTimestamp());
    }

    public function test_ninth_trusted_browser_retires_the_oldest(): void
    {
        $user = User::factory()->create();
        $devices = $this->app->make(TrustedDevices::class);
        $request = Request::create('/login', 'POST');
        $cookies = [];

        foreach (range(1, 9) as $ignored) {
            $cookies[] = $devices->remember($user, $request);
        }

        $oldest = TrustedDevice::query()->where('token_hash', hash('sha256', $cookies[0]->getValue()))->first();
        $newest = TrustedDevice::query()->where('token_hash', hash('sha256', $cookies[8]->getValue()))->first();

        $this->assertNotNull($oldest?->revoked_at);
        $this->assertNull($newest?->revoked_at);
        $this->assertSame(8, TrustedDevice::query()->whereBelongsTo($user)->whereNull('revoked_at')->count());
    }

    private function rememberBrowser(User $user): string
    {
        $response = $this->withPendingLogin($user)->post(route('two-factor.challenge'), [
            'code' => $this->currentCode(),
            'trust_device' => '1',
        ]);

        $response->assertRedirectToRoute('hr.index');
        $cookie = $response->getCookie('hrms_device');
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertGreaterThan(now()->addDays(29)->getTimestamp(), $cookie->getExpiresTime());

        return (string) $cookie->getValue();
    }

    private function withPendingLogin(User $user): static
    {
        return $this->withSession([
            'auth.pending_user_id' => $user->id,
            'auth.pending_since' => now()->getTimestamp(),
        ]);
    }

    private function currentCode(): string
    {
        return (new Google2FA)->getCurrentOtp(UserFactory::TWO_FACTOR_SECRET);
    }
}
