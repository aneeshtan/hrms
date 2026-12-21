<?php

namespace Tests;

use App\Models\User;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Tests refresh the database they run against. Outside in-memory SQLite, only a database whose name marks it as
     * disposable is accepted, so a shell DB_DATABASE override can never point the suite at working data.
     */
    public function createApplication(): Application
    {
        $app = parent::createApplication();
        $connection = (array) $app['config']->get('database.connections.'.$app['config']->get('database.default'));
        $database = (string) ($connection['database'] ?? '');

        if (($connection['driver'] ?? '') !== 'sqlite' && preg_match('/_(scratch|test|testing)(_[a-z0-9_]+)?$/', $database) !== 1) {
            throw new RuntimeException("Refusing to run tests against database [{$database}]: use SQLite or a disposable *_scratch / *_test database.");
        }

        return $app;
    }

    /**
     * Authenticate the way the two-factor challenge does, so staff-only routes accept the session.
     */
    protected function actingAsStaff(User $user): static
    {
        return $this->actingAs($user)->withSession(['auth.logged_in_at' => now()->getTimestamp()]);
    }
}
