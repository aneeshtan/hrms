<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\AuditLog;
use App\Models\TrustedDevice;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AccountPasswordControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_a_person_changes_their_password_and_stays_signed_in(): void
    {
        $user = User::factory()->create();
        $device = TrustedDevice::factory()->create(['user_id' => $user->id]);

        $response = $this->actingAsStaff($user)->from(route('portal.home'))->put(route('account.password.update'), [
            'current_password' => 'password',
            'password' => 'newpass8',
            'password_confirmation' => 'newpass8',
        ]);

        $response->assertRedirect(route('portal.home').'#settings');
        $response->assertSessionHas('status', 'Your password was changed. You stay signed in here. Other browsers will need to sign in again.');
        $this->assertTrue(Hash::check('newpass8', $user->fresh()->password));
        $this->assertNotNull($device->fresh()->revoked_at);
        $this->get(route('hr.index'))->assertOk();

        $entry = AuditLog::query()->where('action', 'password_changed')->sole();
        $this->assertSame($user->id, $entry->user_id);
        $this->assertSame((string) $user->id, $entry->entity_id);
        $this->assertStringNotContainsString('newpass8', json_encode($entry->getAttributes()));
    }

    public function test_a_browser_signed_in_before_the_change_is_signed_out(): void
    {
        $user = User::factory()->create();

        $this->actingAsStaff($user)->put(route('account.password.update'), [
            'current_password' => 'password',
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery',
        ])->assertRedirect();

        $this->actingAs($user)
            ->withSession(['auth.logged_in_at' => now()->subHour()->getTimestamp()])
            ->get(route('portal.home'))
            ->assertRedirectToRoute('login');
    }

    public function test_the_change_moves_this_browser_to_a_new_session_id_so_a_copied_cookie_is_signed_out(): void
    {
        $user = User::factory()->create();
        $oldSessionId = str_repeat('a', 40);

        $this->actingAsStaff($user)->withCookie(config('session.cookie'), $oldSessionId)->put(route('account.password.update'), [
            'current_password' => 'password',
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery',
        ])->assertRedirect();

        $this->assertNotSame($oldSessionId, $this->app['session']->getId());
        $this->assertSame($user->fresh()->password_changed_at->getTimestamp(), session('auth.logged_in_at'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_the_wrong_current_password_is_rejected(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAsStaff($user)->from(route('portal.home'))->put(route('account.password.update'), [
            'current_password' => 'not-the-password',
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery',
        ]);

        $response->assertRedirect(route('portal.home'));
        $response->assertSessionHasErrorsIn('accountPassword', [
            'current_password' => 'The password is incorrect.',
        ]);
        $this->assertTrue(Hash::check('password', $user->fresh()->password));
        $this->assertStringNotContainsString('not-the-password', json_encode(session()->all()));
        $this->assertStringNotContainsString('correct-horse-battery', json_encode(session()->all()));
    }

    public function test_a_missing_current_password_is_rejected(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAsStaff($user)->put(route('account.password.update'), [
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery',
        ]);

        $response->assertSessionHasErrorsIn('accountPassword', [
            'current_password' => 'The current password field is required.',
        ]);
        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    public function test_a_password_shorter_than_eight_characters_is_rejected(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAsStaff($user)->put(route('account.password.update'), [
            'current_password' => 'password',
            'password' => 'short-p',
            'password_confirmation' => 'short-p',
        ]);

        $response->assertSessionHasErrorsIn('accountPassword', [
            'password' => 'The password field must be at least 8 characters.',
        ]);
        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    public function test_password_confirmation_must_match(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAsStaff($user)->put(route('account.password.update'), [
            'current_password' => 'password',
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'different-horse-battery',
        ]);

        $response->assertSessionHasErrorsIn('accountPassword', [
            'password' => 'The password field confirmation does not match.',
        ]);
        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    public function test_the_new_password_must_differ_from_the_current_one(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAsStaff($user)->put(route('account.password.update'), [
            'current_password' => 'password',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $response->assertSessionHasErrorsIn('accountPassword', [
            'password' => 'The password field and current password must be different.',
        ]);
        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    public function test_a_guest_is_sent_to_sign_in(): void
    {
        $this->put(route('account.password.update'), [
            'current_password' => 'password',
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery',
        ])->assertRedirectToRoute('login');
    }

    public function test_repeated_attempts_are_throttled(): void
    {
        $user = User::factory()->create();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->actingAsStaff($user)->put(route('account.password.update'), [
                'current_password' => 'not-the-password',
                'password' => 'correct-horse-battery',
                'password_confirmation' => 'correct-horse-battery',
            ])->assertRedirect();
        }

        $this->actingAsStaff($user)->put(route('account.password.update'), [
            'current_password' => 'password',
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery',
        ])->assertTooManyRequests();
        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }
}
