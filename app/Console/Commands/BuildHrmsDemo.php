<?php

namespace App\Console\Commands;

use App\Demo\HrmsDemo;
use Database\Seeders\HrmsDemoSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Throwable;

class BuildHrmsDemo extends Command
{
    protected $signature = 'hr:demo:build
        {--if-missing : Do nothing when the demo database already exists}
        {--migrate : Only add the new tables and columns to the demo database there is, keeping its sample people}
        {--staff= : How many sample people to create (default 2000)}';

    protected $description = 'Build the HRMS demo afresh: its own database of sample people, replacing the old one';

    public function handle(): int
    {
        if (! HrmsDemo::enabled()) {
            $this->info('The HRMS demo is switched off (HRMS_DEMO_ENABLED).');

            return self::SUCCESS;
        }

        if ($this->option('if-missing') && HrmsDemo::isBuilt()) {
            $this->info('The HRMS demo database is already there.');

            return self::SUCCESS;
        }

        if ($this->option('migrate')) {
            return $this->migrateInPlace();
        }

        $final = HrmsDemo::databasePath();
        $fresh = $final.'.new';
        File::ensureDirectoryExists(dirname($final));
        File::delete([$fresh, $fresh.'-wal', $fresh.'-shm']);
        touch($fresh);

        // Everything from here on, settings, files and cache included, is the demo's, written to the new file.
        HrmsDemo::activate($fresh);
        HrmsDemo::reconnect();
        DB::setDefaultConnection(HrmsDemo::CONNECTION);

        try {
            $this->info('Creating the tables…');
            Artisan::call('migrate', ['--database' => HrmsDemo::CONNECTION, '--force' => true]);

            if ($this->option('staff') !== null) {
                HrmsDemoSeeder::$staff = max(50, (int) $this->option('staff'));
            }

            $this->info('Adding '.HrmsDemoSeeder::$staff.' sample people and their records…');
            $this->laravel->make(HrmsDemoSeeder::class)->setContainer($this->laravel)->setCommand($this)->run();

            // One file to swap in: fold the write-ahead log back into it.
            DB::connection(HrmsDemo::CONNECTION)->statement('PRAGMA wal_checkpoint(TRUNCATE)');
            DB::connection(HrmsDemo::CONNECTION)->statement('PRAGMA journal_mode = DELETE');
        } catch (Throwable $failure) {
            DB::disconnect(HrmsDemo::CONNECTION);
            File::delete([$fresh, $fresh.'-wal', $fresh.'-shm']);
            $this->error('The demo was not rebuilt; the old one is untouched. '.$failure->getMessage());

            throw $failure;
        }

        DB::disconnect(HrmsDemo::CONNECTION);
        File::delete([$final.'-wal', $final.'-shm']);
        rename($fresh, $final);

        // Sessions and cache of the old demo point at people who are gone, and whatever visitors uploaded goes too.
        foreach (['sessions', 'cache', 'files'] as $directory) {
            File::cleanDirectory(storage_path('app/hrms-demo/'.$directory));
        }

        $this->info('The HRMS demo is ready at '.config('hr.demo.hrms.url').'.');

        return self::SUCCESS;
    }

    /**
     * Brings the demo database there is up to the code's tables. Deploy runs this from the new release before it goes
     * live: the rebuild that follows in the background takes minutes, and until it is done the new code would ask the
     * old demo database for tables it does not have yet.
     */
    private function migrateInPlace(): int
    {
        if (! HrmsDemo::isBuilt()) {
            $this->info('There is no HRMS demo database yet; the full build makes one.');

            return self::SUCCESS;
        }

        HrmsDemo::activate();
        HrmsDemo::reconnect();
        DB::setDefaultConnection(HrmsDemo::CONNECTION);

        try {
            Artisan::call('migrate', ['--database' => HrmsDemo::CONNECTION, '--force' => true]);
        } finally {
            DB::disconnect(HrmsDemo::CONNECTION);
        }

        $this->info('The HRMS demo database has the new tables.');

        return self::SUCCESS;
    }
}
