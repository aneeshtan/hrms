<?php

namespace Tests\Feature\Console\Commands;

use App\Security\BackupCipher;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The nightly backup stays on the server and, encrypted, goes to the cloud bucket. A fake mysqldump stands in for the
 * database, so the test checks what leaves the server rather than MySQL itself.
 */
class BackupDatabaseTest extends TestCase
{
    private string $dump;

    private string $binDirectory;

    private string $originalPath;

    private string $backupDirectory;

    private string $storageDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->binDirectory = sys_get_temp_dir().'/backup-bin-'.bin2hex(random_bytes(6));
        mkdir($this->binDirectory);
        // Varied rows, so the compressed dump is larger than the command's minimum for a real dump.
        $this->dump = "-- MySQL dump\nINSERT INTO `users` VALUES (1,'aisha@example.com');\n".bin2hex(random_bytes(400))."\n";
        file_put_contents($this->binDirectory.'/mysqldump', "#!/bin/sh\nprintf '%s' ".escapeshellarg($this->dump)."\n");
        chmod($this->binDirectory.'/mysqldump', 0755);
        $this->originalPath = (string) getenv('PATH');
        $this->setPath($this->binDirectory.':'.$this->originalPath);

        config([
            'database.connections.backup_source' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'hrms', 'username' => 'hrms', 'password' => 'secret'],
            'database.default' => 'backup_source',
            'hr.backup_key' => BackupCipher::generateKey(),
            'filesystems.disks.backups.bucket' => 'hrms-backups',
        ]);
        Storage::fake('backups');
        // A storage folder of its own, so pruning to the newest backups never touches real ones on this machine.
        $this->storageDirectory = sys_get_temp_dir().'/backup-storage-'.bin2hex(random_bytes(6));
        $this->app->useStoragePath($this->storageDirectory);
        $this->backupDirectory = storage_path('app/private/backups');
    }

    protected function tearDown(): void
    {
        $this->setPath($this->originalPath);
        array_map('unlink', glob($this->backupDirectory.'/*') ?: []);
        @rmdir($this->backupDirectory);
        @rmdir(dirname($this->backupDirectory));
        @rmdir(dirname($this->backupDirectory, 2));
        @rmdir($this->storageDirectory);
        @unlink($this->binDirectory.'/mysqldump');
        @rmdir($this->binDirectory);

        parent::tearDown();
    }

    public function test_an_encrypted_copy_is_uploaded_that_restores_the_dump(): void
    {
        $this->artisan('hr:backup-database')
            ->expectsOutputToContain('Encrypted copy uploaded to the cloud')
            ->assertSuccessful();

        $uploaded = Storage::disk('backups')->files('database');
        $this->assertCount(1, $uploaded);
        $this->assertStringEndsWith('.sql.gz.enc', $uploaded[0]);
        $this->assertStringNotContainsString('aisha@example.com', Storage::disk('backups')->get($uploaded[0]));
        $this->assertSame([], glob($this->backupDirectory.'/*.enc'), 'The encrypted temporary file is removed.');

        $encrypted = Storage::disk('backups')->path($uploaded[0]);
        BackupCipher::fromConfig(config('hr.backup_key'))->decryptFile($encrypted, $encrypted.'.restored');
        $this->assertSame($this->dump, gzdecode((string) file_get_contents($encrypted.'.restored')));
    }

    public function test_the_oldest_cloud_copies_are_deleted_only_as_far_as_the_new_one_needs(): void
    {
        Storage::disk('backups')->put('database/database-20261001-013000.sql.gz.enc', str_repeat('x', 1400));
        Storage::disk('backups')->put('database/database-20261002-013000.sql.gz.enc', str_repeat('x', 1400));
        config(['filesystems.disks.backups.limit_gb' => 0.000003]);

        $this->artisan('hr:backup-database')
            ->expectsOutputToContain('Deleted the older cloud copy database/database-20261001-013000.sql.gz.enc')
            ->expectsOutputToContain('Encrypted copy uploaded to the cloud')
            ->assertSuccessful();

        $files = Storage::disk('backups')->files('database');
        $this->assertNotContains('database/database-20261001-013000.sql.gz.enc', $files, 'The oldest copy made room.');
        $this->assertContains('database/database-20261002-013000.sql.gz.enc', $files, 'A copy that still fits is kept.');
        $this->assertCount(2, $files);
        $this->assertLessThanOrEqual(3000, array_sum(array_map(fn (string $file): int => Storage::disk('backups')->size($file), $files)));
    }

    public function test_a_copy_over_the_limit_on_its_own_is_refused_and_nothing_is_deleted(): void
    {
        Storage::disk('backups')->put('database/database-20261001-013000.sql.gz.enc', str_repeat('x', 50));
        config(['filesystems.disks.backups.limit_gb' => 0.0000001]);

        $this->artisan('hr:backup-database')
            ->expectsOutputToContain('Cloud copy failed: Not uploaded: this copy alone is')
            ->assertFailed();

        $this->assertSame(['database/database-20261001-013000.sql.gz.enc'], Storage::disk('backups')->files('database'));
        $this->assertCount(1, glob($this->backupDirectory.'/database-*.sql.gz') ?: [], 'The local backup is kept.');
    }

    public function test_files_other_than_its_own_copies_are_never_deleted(): void
    {
        Storage::disk('backups')->put('database/restore-notes.txt', str_repeat('x', 2900));
        config(['filesystems.disks.backups.limit_gb' => 0.000003]);

        $this->artisan('hr:backup-database')
            ->expectsOutputToContain('Not uploaded: other files keep the bucket at')
            ->assertFailed();

        $this->assertSame(['database/restore-notes.txt'], Storage::disk('backups')->files('database'));
    }

    public function test_a_deploy_goes_on_with_the_local_backup_when_the_cloud_copy_is_refused(): void
    {
        Storage::disk('backups')->put('database/database-20261001-013000.sql.gz.enc', str_repeat('x', 50));
        config(['filesystems.disks.backups.limit_gb' => 0.0000001]);

        $this->artisan('hr:backup-database', ['--cloud-optional' => true])
            ->expectsOutputToContain('Cloud copy failed: Not uploaded')
            ->expectsOutputToContain('Continuing with the local backup only')
            ->assertSuccessful();

        $this->assertCount(1, Storage::disk('backups')->files('database'));
        $this->assertCount(1, glob($this->backupDirectory.'/database-*.sql.gz') ?: []);
    }

    public function test_a_deploy_reuses_a_recent_backup_instead_of_dumping_again(): void
    {
        @mkdir($this->backupDirectory, 0750, true);
        $recent = $this->backupDirectory.'/database-20261023-013000.sql.gz';
        file_put_contents($recent, str_repeat('x', 500));
        touch($recent, time() - 2 * 3600);
        $before = glob($this->backupDirectory.'/database-*.sql.gz') ?: [];

        $this->artisan('hr:backup-database', ['--reuse-within-hours' => 6])
            ->expectsOutputToContain('database-20261023-013000.sql.gz')
            ->assertSuccessful();

        $this->assertSame($before, glob($this->backupDirectory.'/database-*.sql.gz') ?: [], 'No new dump is taken.');
        $this->assertSame([], Storage::disk('backups')->allFiles());

        touch($recent, time() - 7 * 3600);
        $this->artisan('hr:backup-database', ['--reuse-within-hours' => 6])->assertSuccessful();
        $this->assertCount(count($before) + 1, glob($this->backupDirectory.'/database-*.sql.gz') ?: [], 'An older backup is not reused.');
    }

    public function test_only_the_two_newest_backups_are_kept_on_the_server(): void
    {
        @mkdir($this->backupDirectory, 0750, true);
        foreach (['20261026', '20261027', '20261028'] as $day) {
            file_put_contents($this->backupDirectory."/database-{$day}-013000.sql.gz", str_repeat('x', 500));
        }

        $this->artisan('hr:backup-database')->assertSuccessful();

        $kept = array_map('basename', glob($this->backupDirectory.'/database-*.sql.gz') ?: []);
        $this->assertCount(2, $kept);
        $this->assertSame('database-20261028-013000.sql.gz', $kept[0]);
        $this->assertSame($this->dump, gzdecode((string) file_get_contents($this->backupDirectory.'/'.$kept[1])));
    }

    public function test_a_large_dump_arrives_whole_in_the_backup(): void
    {
        // Far past the 1 MB at which Process would spill its own copy of the output to a temp file.
        // yes and head -c write the same bytes on macOS and Linux; od pads its columns differently on each.
        file_put_contents($this->binDirectory.'/mysqldump', "#!/bin/sh\nyes 'INSERT INTO t VALUES (1);' | head -c 18375000\n");

        $this->artisan('hr:backup-database')->expectsOutputToContain('Backed up to')->assertSuccessful();

        $backup = (glob($this->backupDirectory.'/database-*.sql.gz') ?: [])[0];
        $this->assertSame(18_375_000, strlen((string) gzdecode((string) file_get_contents($backup))));
    }

    public function test_a_dump_cut_off_earlier_is_cleared_and_never_reused(): void
    {
        @mkdir($this->backupDirectory, 0750, true);
        $cutOff = $this->backupDirectory.'/database-20261029-112606.sql.gz.partial';
        file_put_contents($cutOff, str_repeat('x', 500));

        $this->artisan('hr:backup-database', ['--reuse-within-hours' => 6])
            ->expectsOutputToContain('Backed up to')
            ->assertSuccessful();

        $this->assertFileDoesNotExist($cutOff);
        $this->assertCount(1, glob($this->backupDirectory.'/database-*.sql.gz') ?: []);
    }

    public function test_no_dump_starts_without_room_for_it(): void
    {
        @mkdir($this->backupDirectory, 0750, true);
        // A sparse file: it reads as 10 TB but takes no space, so the next backup would need about 15 TB free.
        $huge = fopen($this->backupDirectory.'/database-20261029-013003.sql.gz', 'w');
        ftruncate($huge, 10_000_000_000_000);
        fclose($huge);

        $this->artisan('hr:backup-database')
            ->expectsOutputToContain('Database backup not started')
            ->assertFailed();

        $this->assertCount(1, glob($this->backupDirectory.'/database-*') ?: []);
        $this->assertSame([], Storage::disk('backups')->allFiles());
    }

    public function test_the_upload_reports_how_much_of_the_limit_is_used(): void
    {
        $this->artisan('hr:backup-database')
            ->expectsOutputToContain('GB of the 8.00 GB limit')
            ->assertSuccessful();
    }

    public function test_without_a_bucket_the_backup_stays_on_the_server_only(): void
    {
        config(['filesystems.disks.backups.bucket' => null]);

        $this->artisan('hr:backup-database')
            ->expectsOutputToContain('BACKUP_CLOUD_BUCKET is not set')
            ->assertSuccessful();

        $this->assertSame([], Storage::disk('backups')->allFiles());
        $this->assertCount(1, glob($this->backupDirectory.'/database-*.sql.gz') ?: []);
    }

    public function test_a_missing_key_never_uploads_the_dump_unencrypted(): void
    {
        config(['hr.backup_key' => '']);

        $this->artisan('hr:backup-database')
            ->expectsOutputToContain('Cloud copy failed: HR_BACKUP_KEY is missing')
            ->assertFailed();

        $this->assertSame([], Storage::disk('backups')->allFiles());
        $this->assertCount(1, glob($this->backupDirectory.'/database-*.sql.gz') ?: [], 'The local backup is kept.');
    }

    public function test_a_downloaded_backup_is_decrypted_with_the_key(): void
    {
        $this->artisan('hr:backup-database')->assertSuccessful();
        $download = $this->binDirectory.'/database-download.sql.gz.enc';
        copy(Storage::disk('backups')->path(Storage::disk('backups')->files('database')[0]), $download);
        $key = config('hr.backup_key');
        config(['hr.backup_key' => '']);

        $this->artisan('hr:backup-database:decrypt', ['file' => $download, '--key' => $key])->assertSuccessful();
        $this->artisan('hr:backup-database:decrypt', ['file' => $download, '--key' => BackupCipher::generateKey()])
            ->expectsOutputToContain('already exists')
            ->assertFailed();

        $this->assertSame($this->dump, gzdecode((string) file_get_contents(substr($download, 0, -4))));
        unlink($download);
        unlink(substr($download, 0, -4));
    }

    public function test_the_wrong_key_leaves_no_partial_file(): void
    {
        $this->artisan('hr:backup-database')->assertSuccessful();
        $download = $this->binDirectory.'/database-download.sql.gz.enc';
        copy(Storage::disk('backups')->path(Storage::disk('backups')->files('database')[0]), $download);

        $this->artisan('hr:backup-database:decrypt', ['file' => $download, '--key' => BackupCipher::generateKey()])
            ->expectsOutputToContain('wrong key')
            ->assertFailed();

        $this->assertFileDoesNotExist(substr($download, 0, -4));
        unlink($download);
    }

    public function test_a_key_can_be_generated(): void
    {
        $this->artisan('hr:backup-key:generate')->expectsOutputToContain('HR_BACKUP_KEY=base64:')->assertSuccessful();
    }

    private function setPath(string $path): void
    {
        putenv('PATH='.$path);
        $_SERVER['PATH'] = $_ENV['PATH'] = $path;
    }
}
