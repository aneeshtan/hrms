<?php

namespace Tests\Feature\Edition;

use App\Auth\Role;
use App\Models\HrCompany;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * A brand-new install on an empty database file of its own: provisioning stops while the tables are missing, and
 * with --migrate creates them first.
 */
class HrProvisionMigrateTest extends TestCase
{
    private string $database;

    protected function setUp(): void
    {
        parent::setUp();

        $this->database = sys_get_temp_dir().'/hr-provision-'.bin2hex(random_bytes(6)).'.sqlite';
        touch($this->database);

        config([
            'mail.default' => 'array',
            'database.connections.provision_test' => ['driver' => 'sqlite', 'database' => $this->database, 'prefix' => '', 'foreign_key_constraints' => true],
            'database.default' => 'provision_test',
        ]);
    }

    protected function tearDown(): void
    {
        DB::disconnect('provision_test');
        @unlink($this->database);

        parent::tearDown();
    }

    public function test_an_empty_database_needs_migrate_and_is_set_up_with_it(): void
    {
        $answers = [
            '--brand-name' => 'Acme People', '--company' => 'Acme Trading LLC', '--country' => 'GB', '--timezone' => 'Europe/London',
            '--admin-name' => 'Ada Admin', '--admin-email' => 'ada@acme.example',
        ];

        $this->assertSame(1, Artisan::call('hr:provision', $answers));
        $this->assertStringContainsString('--migrate', Artisan::output());
        $this->assertFalse(Schema::hasTable('users'));

        $this->assertSame(0, Artisan::call('hr:provision', $answers + ['--dry-run' => true, '--migrate' => true]));
        $this->assertStringContainsString('Would run', Artisan::output());
        $this->assertFalse(Schema::hasTable('users'));

        $this->assertSame(0, Artisan::call('hr:provision', $answers + ['--migrate' => true]));
        $this->assertTrue(User::query()->where('email', 'ada@acme.example')->where('role', Role::Administrator->value)->exists());
        $company = HrCompany::query()->sole();
        $this->assertSame('USD', $company->currency);
        $this->assertSame('mon_fri', $company->work_pattern);

        $this->assertSame(0, Artisan::call('hr:provision', $answers + ['--migrate' => true]));
        $this->assertStringContainsString('Everything was already in place', Artisan::output());
    }
}
