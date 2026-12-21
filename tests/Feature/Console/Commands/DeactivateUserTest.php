<?php

namespace Tests\Feature\Console\Commands;

use App\Auth\SetupLinks;
use App\Models\User;
use App\Models\UserSetupToken;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DeactivateUserTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_deactivates_the_account_revokes_its_links_and_ends_its_sessions(): void
    {
        $user = User::factory()->create(['email' => 'sam.carter@example.com']);
        $this->app->make(SetupLinks::class)->issue($user);
        DB::table('sessions')->insert(['id' => 'session-1', 'user_id' => $user->id, 'payload' => '', 'last_activity' => now()->getTimestamp()]);

        $this->artisan('hr:user:deactivate', ['email' => 'sam.carter@example.com'])
            ->expectsOutput('Deactivated sam.carter@example.com. Their sessions have ended.')
            ->assertSuccessful();

        $this->assertFalse($user->fresh()->is_active);
        $this->assertSame(0, UserSetupToken::query()->whereBelongsTo($user)->whereNull('revoked_at')->count());
        $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user_deactivated', 'entity_id' => (string) $user->id]);
    }

    public function test_unknown_email_fails(): void
    {
        $command = $this->artisan('hr:user:deactivate', ['email' => 'nobody@example.com']);

        $command->expectsOutput('No account uses that email.')->assertFailed();
    }
}
