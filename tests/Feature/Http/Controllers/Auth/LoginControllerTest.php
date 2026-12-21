<?php

namespace Tests\Feature\Http\Controllers\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LoginControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_login_page_renders_the_sign_in_form(): void
    {
        $response = $this->get(route('login'));

        $response->assertSeeText('Work email');
    }

    public function test_correct_password_continues_to_the_two_factor_challenge_without_signing_in(): void
    {
        $user = User::factory()->create(['email' => 'sam.carter@example.com']);

        $response = $this->post(route('login'), ['email' => 'Sam.Carter@Example.com', 'password' => 'password']);

        $response->assertRedirectToRoute('two-factor.challenge');
        $response->assertSessionHas('auth.pending_user_id', $user->id);
        $this->assertGuest();
    }

    public function test_wrong_password_is_rejected_with_a_generic_message_and_audited(): void
    {
        $user = User::factory()->create(['email' => 'sam.carter@example.com']);

        $response = $this->post(route('login'), ['email' => 'sam.carter@example.com', 'password' => 'wrong-password']);

        $response->assertSessionHasErrors(['email' => 'The email or password is incorrect.']);
        $response->assertSessionMissing('auth.pending_user_id');
        $this->assertGuest();
        $this->assertDatabaseHas('audit_logs', ['action' => 'login_failed', 'entity_type' => 'user', 'entity_id' => (string) $user->id]);
    }

    public function test_unknown_email_gets_the_same_message(): void
    {
        $response = $this->post(route('login'), ['email' => 'nobody@example.com', 'password' => 'password']);

        $response->assertSessionHasErrors(['email' => 'The email or password is incorrect.']);
        $response->assertSessionMissing('auth.pending_user_id');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function accountsThatCannotSignIn(): array
    {
        return [
            'deactivated account' => ['inactive'],
            'setup not completed' => ['pendingSetup'],
        ];
    }

    #[DataProvider('accountsThatCannotSignIn')]
    public function test_accounts_that_cannot_sign_in_get_the_same_message(string $factoryState): void
    {
        User::factory()->{$factoryState}()->create(['email' => 'sam.carter@example.com']);

        $response = $this->post(route('login'), ['email' => 'sam.carter@example.com', 'password' => 'password']);

        $response->assertSessionHasErrors(['email' => 'The email or password is incorrect.']);
        $response->assertSessionMissing('auth.pending_user_id');
    }

    public function test_empty_submission_reports_both_required_fields(): void
    {
        $response = $this->post(route('login'), []);

        $response->assertSessionHasErrors([
            'email' => 'The email field is required.',
            'password' => 'The password field is required.',
        ]);
    }

    public function test_sixth_attempt_within_a_minute_returns_429(): void
    {
        User::factory()->create(['email' => 'sam.carter@example.com']);
        foreach (range(1, 5) as $attempt) {
            $this->post(route('login'), ['email' => 'sam.carter@example.com', 'password' => 'wrong-password']);
        }

        $response = $this->post(route('login'), ['email' => 'sam.carter@example.com', 'password' => 'password']);

        $response->assertTooManyRequests();
    }

    public function test_sign_out_ends_the_session_and_is_audited(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAsStaff($user)->post(route('logout'));

        $response->assertRedirectToRoute('login');
        $this->assertGuest();
        $this->assertDatabaseHas('audit_logs', ['action' => 'logout', 'user_id' => $user->id]);
    }

    public function test_signed_in_staff_visiting_login_are_sent_to_the_hr_centre(): void
    {
        $response = $this->actingAsStaff(User::factory()->create())->get(route('login'));

        $response->assertRedirectToRoute('hr.index');
    }

    public function test_a_password_without_a_confirmed_authenticator_cannot_sign_in(): void
    {
        User::factory()->create([
            'email' => 'sam.carter@example.com',
            'two_factor_secret' => null,
            'two_factor_confirmed_at' => null,
        ]);

        $response = $this->post(route('login'), ['email' => 'sam.carter@example.com', 'password' => 'password']);

        $response->assertSessionHasErrors(['email' => 'The email or password is incorrect.']);
        $response->assertSessionMissing('auth.pending_user_id');
        $this->assertGuest();
    }

    public function test_there_is_no_password_free_sign_in_link(): void
    {
        $this->assertFalse(Route::has('login.link'));
        $this->get('/login/link/'.str_repeat('a', 64))->assertNotFound();
        $this->assertGuest();
    }
}
