<?php

namespace Tests\Feature\Http\Middleware;

use App\Auth\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class EnsureStaffSessionTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_staff_with_a_current_session_reach_the_hr_centre(): void
    {
        $user = User::factory()->role(Role::Employee)->create(['name' => 'Sam Carter']);

        $response = $this->actingAsStaff($user)->get(route('hr.index'));

        $response->assertOk();
        $response->assertSeeText('Sam Carter');
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $response = $this->get(route('hr.index'));

        $response->assertRedirectToRoute('login');
    }

    public function test_session_that_skipped_the_two_factor_challenge_is_ended(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('hr.index'));

        $response->assertRedirectToRoute('login');
        $this->assertGuest();
    }

    public function test_deactivated_account_is_signed_out(): void
    {
        $user = User::factory()->inactive()->create();

        $response = $this->actingAsStaff($user)->get(route('hr.index'));

        $response->assertRedirectToRoute('login');
        $response->assertSessionHas('status', 'Your session has ended. Please sign in again.');
        $this->assertGuest();
    }

    public function test_account_that_has_not_completed_setup_is_signed_out(): void
    {
        $user = User::factory()->pendingSetup()->create();

        $response = $this->actingAsStaff($user)->get(route('hr.index'));

        $response->assertRedirectToRoute('login');
        $this->assertGuest();
    }

    public function test_a_session_opened_by_a_sign_in_link_ends_for_an_account_without_an_authenticator(): void
    {
        $user = User::factory()->create(['two_factor_secret' => null, 'two_factor_confirmed_at' => null]);

        $response = $this->actingAs($user)
            ->withSession(['auth.logged_in_at' => now()->getTimestamp(), 'auth.method' => 'login_link'])
            ->get(route('hr.index'));

        $response->assertRedirectToRoute('login');
        $this->assertGuest();
    }

    public function test_session_older_than_twelve_hours_is_ended(): void
    {
        $user = User::factory()->create(['password_changed_at' => now()->subDays(2)]);

        $response = $this->actingAs($user)
            ->withSession(['auth.logged_in_at' => now()->subMinutes(721)->getTimestamp()])
            ->get(route('hr.index'));

        $response->assertRedirectToRoute('login');
        $this->assertGuest();
    }

    public function test_password_change_after_sign_in_ends_the_older_session(): void
    {
        $user = User::factory()->create(['password_changed_at' => now()]);

        $response = $this->actingAs($user)
            ->withSession(['auth.logged_in_at' => now()->subMinutes(10)->getTimestamp()])
            ->get(route('hr.index'));

        $response->assertRedirectToRoute('login');
        $this->assertGuest();
    }

    public function test_json_request_with_an_ended_session_returns_401(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->getJson(route('hr.index'));

        $response->assertUnauthorized();
    }
}
