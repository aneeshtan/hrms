<?php

namespace Tests\Feature\Http\Controllers\Auth;

use App\Auth\TwoFactor;
use App\Auth\TwoFactorAttempts;
use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class TwoFactorChallengeControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_sign_in_ignores_an_intended_url_on_another_host(): void
    {
        $user = User::factory()->create();

        $response = $this->withSession([
            'auth.pending_user_id' => $user->id,
            'auth.pending_since' => now()->getTimestamp(),
            'url.intended' => 'https://evil.test/phish',
        ])->post(route('two-factor.challenge'), ['code' => $this->currentCode()]);

        $response->assertRedirectToRoute('hr.index');
        $this->assertAuthenticatedAs($user);
    }

    public function test_valid_authenticator_code_signs_in_and_records_the_login(): void
    {
        $user = User::factory()->create();

        $response = $this->withPendingLogin($user)->post(route('two-factor.challenge'), ['code' => $this->currentCode()]);

        $response->assertRedirectToRoute('hr.index');
        $response->assertSessionHas('auth.logged_in_at');
        $response->assertSessionMissing('auth.pending_user_id');
        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->fresh()->last_login_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'login_succeeded', 'user_id' => $user->id]);
    }

    public function test_code_from_an_already_used_time_step_is_rejected(): void
    {
        $user = User::factory()->create();
        $code = $this->currentCode();
        $user->forceFill(['two_factor_last_timestep' => intdiv(time(), 30)])->save();

        $response = $this->withPendingLogin($user)->post(route('two-factor.challenge'), ['code' => $code]);

        $response->assertSessionHasErrors(['code' => 'That code is not valid. Try again.']);
        $this->assertGuest();
    }

    public function test_malformed_code_is_rejected_and_audited(): void
    {
        $user = User::factory()->create();

        $response = $this->withPendingLogin($user)->post(route('two-factor.challenge'), ['code' => '12345']);

        $response->assertSessionHasErrors(['code' => 'That code is not valid. Try again.']);
        $this->assertGuest();
        $this->assertDatabaseHas('audit_logs', ['action' => 'two_factor_failed', 'entity_id' => (string) $user->id]);
    }

    public function test_recovery_code_signs_in_once_and_reports_the_codes_left(): void
    {
        $user = User::factory()->create();
        $twoFactor = $this->app->make(TwoFactor::class);
        $codes = $twoFactor->generateRecoveryCodes();
        $user->forceFill(['two_factor_recovery_codes' => $twoFactor->hashRecoveryCodes($codes)])->save();

        $response = $this->withPendingLogin($user)->post(route('two-factor.challenge'), ['recovery_code' => strtoupper($codes[0])]);

        $response->assertRedirectToRoute('hr.index');
        $response->assertSessionHas('status', 'You signed in with a recovery code. 9 recovery codes left.');
        $this->assertAuthenticatedAs($user);
        $this->assertCount(9, $user->fresh()->two_factor_recovery_codes);
    }

    public function test_used_recovery_code_is_rejected(): void
    {
        $user = User::factory()->create();
        $twoFactor = $this->app->make(TwoFactor::class);
        [$usedCode, $unusedCode] = $twoFactor->generateRecoveryCodes();
        $user->forceFill(['two_factor_recovery_codes' => $twoFactor->hashRecoveryCodes([$unusedCode])])->save();

        $response = $this->withPendingLogin($user)->post(route('two-factor.challenge'), ['recovery_code' => $usedCode]);

        $response->assertSessionHasErrors(['recovery_code' => 'That code is not valid. Try again.']);
        $this->assertGuest();
    }

    public function test_challenge_page_without_a_password_step_redirects_to_login(): void
    {
        $response = $this->get(route('two-factor.challenge'));

        $response->assertRedirectToRoute('login');
    }

    public function test_password_step_older_than_five_minutes_must_be_repeated(): void
    {
        $user = User::factory()->create();

        $response = $this->withSession(['auth.pending_user_id' => $user->id, 'auth.pending_since' => now()->subMinutes(6)->getTimestamp()])
            ->post(route('two-factor.challenge'), ['code' => $this->currentCode()]);

        $response->assertRedirectToRoute('login');
        $this->assertGuest();
    }

    public function test_empty_submission_asks_for_a_code(): void
    {
        $user = User::factory()->create();

        $response = $this->withPendingLogin($user)->post(route('two-factor.challenge'), []);

        $response->assertSessionHasErrors(['code' => 'Enter the 6-digit code from your authenticator app or a recovery code.']);
    }

    public function test_sixth_code_attempt_within_a_minute_returns_429(): void
    {
        $user = User::factory()->create();
        $this->withPendingLogin($user);
        foreach (range(1, 5) as $attempt) {
            $this->post(route('two-factor.challenge'), ['code' => '12345']);
        }

        $response = $this->post(route('two-factor.challenge'), ['code' => $this->currentCode()]);

        $response->assertTooManyRequests();
    }

    public function test_ten_wrong_codes_end_the_pending_sign_in_and_the_next_attempt_lands_on_login(): void
    {
        $user = User::factory()->create();
        $this->withoutMiddleware(ThrottleRequests::class)->withPendingLogin($user);

        foreach (range(1, 9) as $attempt) {
            $this->post(route('two-factor.challenge'), ['code' => '000000'])->assertSessionHasErrors('code');
        }

        $locked = $this->post(route('two-factor.challenge'), ['code' => '000000']);

        $locked->assertRedirectToRoute('login');
        $locked->assertSessionMissing('auth.pending_user_id');
        $locked->assertSessionMissing('auth.pending_since');
        $locked->assertSessionHas('status', TwoFactorAttempts::LOCKED_MESSAGE);
        $this->assertDatabaseHas('audit_logs', ['action' => 'two_factor_locked', 'entity_id' => (string) $user->id]);

        $this->post(route('two-factor.challenge'), ['code' => $this->currentCode()])->assertRedirectToRoute('login');
        $this->assertGuest();
    }

    public function test_the_lock_outlasts_a_fresh_password_step_and_refuses_even_a_correct_code_until_the_day_is_over(): void
    {
        $user = User::factory()->create();
        $twoFactor = $this->app->make(TwoFactor::class);
        $codes = $twoFactor->generateRecoveryCodes();
        $user->forceFill(['two_factor_recovery_codes' => $twoFactor->hashRecoveryCodes($codes)])->save();
        $this->withoutMiddleware(ThrottleRequests::class)->withPendingLogin($user);

        foreach (range(1, TwoFactorAttempts::MAX_FAILURES) as $attempt) {
            $this->post(route('two-factor.challenge'), ['code' => '000000']);
        }

        $this->withPendingLogin($user);
        $this->get(route('two-factor.challenge'))
            ->assertRedirectToRoute('login')
            ->assertSessionHas('status', TwoFactorAttempts::LOCKED_MESSAGE);

        $this->withPendingLogin($user);
        $correct = $this->post(route('two-factor.challenge'), ['code' => $this->currentCode()]);
        $correct->assertRedirectToRoute('login');
        $correct->assertSessionMissing('auth.pending_user_id');

        $this->withPendingLogin($user);
        $this->post(route('two-factor.challenge'), ['recovery_code' => $codes[0]])->assertRedirectToRoute('login');
        $this->assertGuest();
        $this->assertCount(10, $user->fresh()->two_factor_recovery_codes);

        $this->travel(25)->hours();
        $user->forceFill(['two_factor_last_timestep' => null])->save();
        $this->withPendingLogin($user);
        $this->post(route('two-factor.challenge'), ['code' => $this->currentCode()])->assertRedirectToRoute('hr.index');
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_correct_code_after_nine_failures_signs_in_and_resets_the_counter(): void
    {
        $user = User::factory()->create();
        $this->withoutMiddleware(ThrottleRequests::class)->withPendingLogin($user);

        foreach (range(1, 9) as $attempt) {
            $this->post(route('two-factor.challenge'), ['code' => '000000'])->assertSessionHasErrors('code');
        }

        $this->post(route('two-factor.challenge'), ['code' => $this->currentCode()])->assertRedirectToRoute('hr.index');
        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'two_factor_locked']);

        auth()->logout();
        $this->flushSession();
        $this->withPendingLogin($user);
        $response = $this->post(route('two-factor.challenge'), ['code' => '000000']);

        $response->assertSessionHasErrors('code');
        $response->assertSessionHas('auth.pending_user_id', $user->id);
    }

    private function withPendingLogin(User $user): static
    {
        return $this->withSession(['auth.pending_user_id' => $user->id, 'auth.pending_since' => now()->getTimestamp()]);
    }

    private function currentCode(): string
    {
        return (new Google2FA)->getCurrentOtp(UserFactory::TWO_FACTOR_SECRET);
    }
}
