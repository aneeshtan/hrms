<?php

namespace Tests\Feature\Http\Controllers;

use App\Auth\SetupLinks;
use App\Auth\TrustedDevices;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Models\UserSetupToken;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class AccountSetupControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_valid_link_shows_the_password_form(): void
    {
        $user = User::factory()->pendingSetup()->create();

        $response = $this->get(route('setup.show', ['token' => $this->issueToken($user)]));

        $response->assertSeeText('Choose a password');
        $response->assertSee('minlength="8"', false);
        $response->assertSeeText('At least 8 characters.');
    }

    public function test_person_name_is_escaped_on_the_setup_page(): void
    {
        $user = User::factory()->pendingSetup()->create(['name' => '<script>alert("x")</script>']);

        $response = $this->get(route('setup.show', ['token' => $this->issueToken($user)]));

        $response->assertSee('&lt;script&gt;', false);
        $response->assertDontSee('<script>alert("x")</script>', false);
    }

    public function test_expired_link_returns_410(): void
    {
        $user = User::factory()->pendingSetup()->create();
        $token = $this->issueToken($user);
        $this->travel(73)->hours();

        $response = $this->get(route('setup.show', ['token' => $token]));

        $response->assertGone();
        $response->assertSeeText('The setup link is invalid, has expired or was already used.');
    }

    public function test_link_replaced_by_a_newer_link_returns_410(): void
    {
        $user = User::factory()->pendingSetup()->create();
        $replacedToken = $this->issueToken($user);
        $this->issueToken($user);

        $response = $this->get(route('setup.show', ['token' => $replacedToken]));

        $response->assertGone();
    }

    public function test_malformed_token_returns_410(): void
    {
        $response = $this->get(route('setup.show', ['token' => 'not-a-real-token']));

        $response->assertGone();
    }

    public function test_password_shorter_than_eight_characters_is_rejected(): void
    {
        $user = User::factory()->pendingSetup()->create();

        $response = $this->post(route('setup.password', ['token' => $this->issueToken($user)]), [
            'password' => 'short-p',
            'password_confirmation' => 'short-p',
        ]);

        $response->assertSessionHasErrors(['password' => 'The password field must be at least 8 characters.']);
    }

    public function test_password_confirmation_must_match(): void
    {
        $user = User::factory()->pendingSetup()->create();

        $response = $this->post(route('setup.password', ['token' => $this->issueToken($user)]), [
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'different-horse-battery',
        ]);

        $response->assertSessionHasErrors(['password' => 'The password field confirmation does not match.']);
    }

    public function test_two_factor_step_without_the_password_step_returns_to_the_password_form(): void
    {
        $user = User::factory()->pendingSetup()->create();
        $token = $this->issueToken($user);

        $response = $this->get(route('setup.two-factor', ['token' => $token]));

        $response->assertRedirectToRoute('setup.show', ['token' => $token]);
    }

    public function test_wrong_authenticator_code_saves_nothing_and_keeps_the_link_usable(): void
    {
        $user = User::factory()->pendingSetup()->create();
        $token = $this->issueToken($user);
        $this->post(route('setup.password', ['token' => $token]), ['password' => 'correct-horse-battery', 'password_confirmation' => 'correct-horse-battery']);

        $response = $this->post(route('setup.two-factor.confirm', ['token' => $token]), ['code' => '12345']);

        $response->assertSessionHasErrors(['code' => 'That code is not valid. Check the time on your phone and try again.']);
        $this->assertNull(UserSetupToken::query()->whereBelongsTo($user)->sole()->used_at);
        $this->assertNull($user->fresh()->password);
    }

    public function test_completing_setup_saves_the_password_and_encrypted_authenticator_and_shows_recovery_codes_once(): void
    {
        $user = User::factory()->pendingSetup()->create();
        $token = $this->issueToken($user);
        $this->post(route('setup.password', ['token' => $token]), ['password' => 'newpass8', 'password_confirmation' => 'newpass8']);
        $this->get(route('setup.two-factor', ['token' => $token]))->assertSee('data:image/svg+xml;base64,', false);
        $secret = session('setup.two_factor_secret');

        $response = $this->post(route('setup.two-factor.confirm', ['token' => $token]), ['code' => (new Google2FA)->getCurrentOtp($secret)]);

        $response->assertRedirectToRoute('setup.complete');
        $user->refresh();
        $this->assertTrue(Hash::check('newpass8', $user->password));
        $this->assertSame($secret, $user->two_factor_secret);
        $this->assertTrue($user->hasCompletedSetup());
        $this->assertStringStartsWith('vault:', DB::table('users')->where('id', $user->id)->value('two_factor_secret'));
        $this->assertNotNull(UserSetupToken::query()->whereBelongsTo($user)->sole()->used_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'account_setup_completed', 'user_id' => $user->id]);
        $this->get(route('setup.complete'))->assertViewHas('recoveryCodes', fn (array $codes): bool => count($codes) === 10);
        $this->get(route('setup.complete'))->assertRedirectToRoute('login');
    }

    public function test_repeating_the_password_step_keeps_the_authenticator_key_already_scanned(): void
    {
        $user = User::factory()->pendingSetup()->create();
        $token = $this->issueToken($user);
        $this->post(route('setup.password', ['token' => $token]), ['password' => 'first-pass', 'password_confirmation' => 'first-pass']);
        $scannedSecret = session('setup.two_factor_secret');
        $this->post(route('setup.password', ['token' => $token]), ['password' => 'second-pass', 'password_confirmation' => 'second-pass']);

        $response = $this->post(route('setup.two-factor.confirm', ['token' => $token]), ['code' => (new Google2FA)->getCurrentOtp($scannedSecret)]);

        $response->assertRedirectToRoute('setup.complete');
        $user->refresh();
        $this->assertSame($scannedSecret, $user->two_factor_secret);
        $this->assertTrue(Hash::check('second-pass', $user->password));
    }

    public function test_a_newer_setup_link_gets_a_new_authenticator_key(): void
    {
        $user = User::factory()->pendingSetup()->create();
        $this->post(route('setup.password', ['token' => $this->issueToken($user)]), ['password' => 'first-pass', 'password_confirmation' => 'first-pass']);
        $firstSecret = session('setup.two_factor_secret');

        $this->post(route('setup.password', ['token' => $this->issueToken($user)]), ['password' => 'first-pass', 'password_confirmation' => 'first-pass']);

        $this->assertNotSame($firstSecret, session('setup.two_factor_secret'));
    }

    public function test_completing_setup_forgets_browsers_trusted_for_that_account(): void
    {
        $user = User::factory()->pendingSetup()->create();
        $this->app->make(TrustedDevices::class)->remember($user, Request::create('/setup', 'GET'));
        $token = $this->issueToken($user);
        $this->post(route('setup.password', ['token' => $token]), [
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery',
        ]);
        $this->get(route('setup.two-factor', ['token' => $token]));
        $secret = session('setup.two_factor_secret');

        $response = $this->post(route('setup.two-factor.confirm', ['token' => $token]), [
            'code' => (new Google2FA)->getCurrentOtp($secret),
        ]);

        $response->assertRedirectToRoute('setup.complete');
        $this->assertNotNull(TrustedDevice::query()->whereBelongsTo($user)->sole()->revoked_at);
    }

    public function test_wrong_setup_code_keeps_browsers_trusted_for_that_account(): void
    {
        $user = User::factory()->pendingSetup()->create();
        $this->app->make(TrustedDevices::class)->remember($user, Request::create('/setup', 'GET'));
        $token = $this->issueToken($user);
        $this->post(route('setup.password', ['token' => $token]), [
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery',
        ]);

        $response = $this->post(route('setup.two-factor.confirm', ['token' => $token]), ['code' => '12345']);

        $response->assertSessionHasErrors(['code' => 'That code is not valid. Check the time on your phone and try again.']);
        $this->assertNull(TrustedDevice::query()->whereBelongsTo($user)->sole()->revoked_at);
    }

    private function issueToken(User $user): string
    {
        return Str::afterLast($this->app->make(SetupLinks::class)->issue($user), '/');
    }
}
