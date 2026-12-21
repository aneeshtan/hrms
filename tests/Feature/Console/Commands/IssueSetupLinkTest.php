<?php

namespace Tests\Feature\Console\Commands;

use App\Auth\SetupLinks;
use App\Models\User;
use App\Models\UserSetupToken;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class IssueSetupLinkTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_issues_a_new_link_and_revokes_the_previous_one(): void
    {
        $user = User::factory()->create(['email' => 'sam.carter@example.com']);
        $this->app->make(SetupLinks::class)->issue($user);

        $this->artisan('hr:user:setup-link', ['email' => 'sam.carter@example.com'])
            ->expectsOutputToContain('/setup/')
            ->assertSuccessful();

        $this->assertSame(1, UserSetupToken::query()->whereBelongsTo($user)->whereNotNull('revoked_at')->count());
        $this->assertSame(1, UserSetupToken::query()->whereBelongsTo($user)->whereNull('revoked_at')->count());
    }

    public function test_unknown_email_fails(): void
    {
        $command = $this->artisan('hr:user:setup-link', ['email' => 'nobody@example.com']);

        $command->expectsOutput('No account uses that email.')->assertFailed();
    }

    public function test_deactivated_account_fails_without_issuing_a_link(): void
    {
        User::factory()->inactive()->create(['email' => 'sam.carter@example.com']);

        $this->artisan('hr:user:setup-link', ['email' => 'sam.carter@example.com'])
            ->expectsOutput('That account is deactivated.')
            ->assertFailed();

        $this->assertDatabaseCount('user_setup_tokens', 0);
    }
}
