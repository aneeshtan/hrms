<?php

namespace Tests\Feature\Console\Commands;

use App\Models\User;
use App\Models\UserSetupToken;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class IssuePendingSetupLinksTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_prints_one_link_for_each_person_who_has_not_finished_setup(): void
    {
        $waiting = User::factory()->pendingSetup()->create(['name' => 'Ada Waiting', 'email' => 'ada@example.com']);
        User::factory()->create(['email' => 'finished@example.com']);

        $this->artisan('hr:user:setup-links')
            ->expectsOutputToContain('Ada Waiting <ada@example.com>')
            ->expectsOutputToContain('/setup/')
            ->doesntExpectOutputToContain('finished@example.com')
            ->assertSuccessful();

        $this->assertSame(1, UserSetupToken::query()->whereBelongsTo($waiting)->count());
    }

    public function test_reports_when_everyone_has_already_finished(): void
    {
        User::factory()->create();

        $this->artisan('hr:user:setup-links')
            ->expectsOutput('Everyone who can sign in has already finished setup.')
            ->assertSuccessful();

        $this->assertDatabaseCount('user_setup_tokens', 0);
    }
}
