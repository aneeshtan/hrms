<?php

namespace Tests\Feature\Demo;

use App\Demo\HrmsDemo;
use Illuminate\Support\Facades\File;
use PDO;
use Tests\TestCase;

/**
 * Deploy brings the demo's own database up to the new code's tables before the new release goes live, keeping its
 * sample people: the full rebuild runs afterwards in the background and takes minutes. The demo's storage is moved to
 * a temporary folder, so the real demo database is never touched.
 */
class BuildHrmsDemoTest extends TestCase
{
    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir().'/hrms-demo-test-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->storage.'/app/hrms-demo');
        $this->app->useStoragePath($this->storage);
    }

    protected function tearDown(): void
    {
        HrmsDemo::deactivate();
        File::deleteDirectory($this->storage);

        parent::tearDown();
    }

    /** @return list<string> */
    private function tablesOf(string $file): array
    {
        $tables = (new PDO('sqlite:'.$file))->query("select name from sqlite_master where type = 'table'")->fetchAll(PDO::FETCH_COLUMN);

        return array_values($tables);
    }

    public function test_migrate_adds_the_new_tables_to_the_demo_database_and_keeps_what_is_in_it(): void
    {
        $file = HrmsDemo::databasePath();
        $old = new PDO('sqlite:'.$file);
        $old->exec('create table sample_people (name text)');
        $old->exec("insert into sample_people values ('Sample Chief')");
        $old = null;

        $this->artisan('hr:demo:build', ['--migrate' => true])->assertSuccessful();

        $this->assertContains('hr_approval_delegations', $this->tablesOf($file));
        $this->assertContains('users', $this->tablesOf($file));
        $this->assertSame('Sample Chief', (new PDO('sqlite:'.$file))->query('select name from sample_people')->fetchColumn());
        $this->assertFileDoesNotExist($file.'.new');
    }

    public function test_migrate_leaves_a_missing_demo_database_to_the_full_build(): void
    {
        $this->artisan('hr:demo:build', ['--migrate' => true])
            ->expectsOutputToContain('the full build makes one')
            ->assertSuccessful();

        $this->assertFileDoesNotExist(HrmsDemo::databasePath());
    }
}
