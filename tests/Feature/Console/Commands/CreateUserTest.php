<?php

namespace Tests\Feature\Console\Commands;

use App\Auth\Role;
use App\Models\User;
use App\Models\UserSetupToken;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class CreateUserTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_creates_an_account_that_must_complete_setup_and_prints_its_link(): void
    {
        $this->artisan('hr:user:create', ['email' => 'Sam.Carter@Example.com', '--name' => 'Sam Carter', '--role' => 'employee'])
            ->expectsOutputToContain('/setup/')
            ->assertSuccessful();

        $user = User::query()->where('email', 'sam.carter@example.com')->sole();
        $this->assertSame(Role::Employee, $user->role);
        $this->assertNull($user->password);
        $this->assertFalse($user->hasCompletedSetup());
        $this->assertTrue(UserSetupToken::query()->whereBelongsTo($user)->sole()->isUsable());
        $this->assertDatabaseHas('audit_logs', ['action' => 'user_created', 'entity_id' => (string) $user->id]);
    }

    public function test_refuses_to_give_a_person_a_machine_role(): void
    {
        $this->artisan('hr:user:create', ['email' => 'erp@example.com', '--name' => 'ERP sync', '--role' => 'machine_service'])
            ->expectsOutput('The selected role is invalid.')
            ->assertFailed();

        $this->assertDatabaseCount('users', 0);
    }

    public function test_refuses_an_email_that_already_has_an_account(): void
    {
        User::factory()->create(['email' => 'sam.carter@example.com']);

        $this->artisan('hr:user:create', ['email' => 'sam.carter@example.com', '--name' => 'Sam Carter', '--role' => 'employee'])
            ->expectsOutput('The email has already been taken.')
            ->assertFailed();

        $this->assertDatabaseCount('users', 1);
    }

    public function test_requires_a_name(): void
    {
        $this->artisan('hr:user:create', ['email' => 'sam.carter@example.com', '--role' => 'employee'])
            ->expectsOutput('The name field is required.')
            ->assertFailed();

        $this->assertDatabaseCount('users', 0);
    }
}
