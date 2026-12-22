<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database with a test account for local work and tests. The account has a known password
     * and a published authenticator secret, so it is never created in production.
     */
    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->warn('Skipped: the test account is never created in production.');

            return;
        }

        // User::factory(10)->create();

        User::factory()->create([
            'name' => 'Test User',
            'email' => 'test@example.com',
        ]);
    }
}
