<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class DatabaseSeederTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_the_seeder_creates_the_test_account_outside_production(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertDatabaseHas('users', ['email' => 'test@example.com']);
    }

    public function test_the_seeder_never_creates_the_test_account_in_production(): void
    {
        $this->assertDatabaseCount('users', 0);
        $previous = $this->app['env'];
        $this->app['env'] = 'production';

        try {
            $this->app->make(DatabaseSeeder::class)->setContainer($this->app)->__invoke();
        } finally {
            $this->app['env'] = $previous;
        }

        $this->assertFalse(User::query()->where('email', 'test@example.com')->exists());
    }
}
