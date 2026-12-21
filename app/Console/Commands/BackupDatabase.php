<?php

namespace App\Console\Commands;

use App\Security\BackupCipher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FileAttributes;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * A compressed copy of the whole database, taken nightly and by a deploy script right before migrations run. The password is
 * passed to mysqldump through its environment, never on the command line. Fails loudly, so a deploy never migrates
 * unbacked. Light gzip compression keeps the dump fast while the site is in maintenance; the file is somewhat larger.
 *
 * Only the two newest backups stay on the server (--keep). A dump is written as .partial and renamed only once it is
 * complete, so one cut off by a crash or a full disk never counts as a backup, and no dump starts without room for it.
 *
 * When the "backups" cloud disk has a bucket, the copy is also encrypted with HR_BACKUP_KEY and uploaded, so the
 * database survives the loss of the server. It is never uploaded unencrypted. To stay inside the free tier, the oldest
 * cloud copies are deleted first, only as many as the new copy needs to fit under BACKUP_CLOUD_LIMIT_GB; a copy that is
 * over the limit on its own is refused and nothing is deleted.
 *
 * A deploy script passes --cloud-optional: migrations need only the copy on this server, so a refused or failed cloud copy is
 * reported without taking the site down with it. The nightly run still fails on it, so the problem is seen.
 *
 * It may also pass --reuse-within-hours: when a backup on this server is that recent (usually the nightly one),
 * no new dump is taken, so the site is not held in maintenance while the whole database is copied again. Changes made
 * since that backup are not in it; a deploy that must cover them sets BACKUP_REUSE_HOURS=0.
 */
class BackupDatabase extends Command
{
    private const GIGABYTE = 1_000_000_000;

    /** Room a new dump needs beyond the size of the last one: the database only grows, and the disk must not fill up. */
    private const SPACE_MARGIN = 1.5;

    /** Room needed when there is no earlier backup to measure. */
    private const MINIMUM_FREE_BYTES = 1_000_000_000;

    protected $signature = 'hr:backup-database {--keep=2 : How many backups to keep on this server, the new one included} {--cloud-optional : Succeed with the local backup when the cloud copy fails} {--reuse-within-hours=0 : Take no new backup when one on this server is at most this many hours old}';

    protected $description = 'Save a compressed copy of the database under storage/app/private/backups and upload an encrypted copy';

    public function handle(): int
    {
        $connection = (array) config('database.connections.'.config('database.default'));

        if (! in_array($connection['driver'] ?? '', ['mysql', 'mariadb'], true)) {
            $this->error('Only MySQL and MariaDB databases are backed up by this command.');

            return self::FAILURE;
        }

        $directory = storage_path('app/private/backups');
        @mkdir($directory, 0750, true);

        $reuseHours = (float) $this->option('reuse-within-hours');
        if ($reuseHours > 0 && ($recent = $this->recentBackup($directory, $reuseHours)) !== null) {
            $this->info(sprintf('Using %s, taken %s; no new backup (--reuse-within-hours=%s).',
                str_replace(base_path().'/', '', $recent), now()->subSeconds(time() - (int) filemtime($recent))->diffForHumans(), $this->option('reuse-within-hours')));

            return self::SUCCESS;
        }
        // A dump cut off by a crash or a full disk is left as .partial and never counts as a backup; clear any now.
        array_map('unlink', glob($directory.'/database-*.sql.gz.partial') ?: []);

        $needed = $this->spaceNeeded($directory);
        $free = disk_free_space($directory);
        if ($free !== false && $free < $needed) {
            $this->error(sprintf('Database backup not started: %s GB free on the server, and a backup needs about %s GB. Free some disk space and try again.',
                number_format($free / self::GIGABYTE, 1), number_format($needed / self::GIGABYTE, 1)));

            return self::FAILURE;
        }

        $file = $directory.'/database-'.now()->format('Ymd-His').'.sql.gz';
        $partial = $file.'.partial';

        $dump = new Process([
            'mysqldump', '--single-transaction', '--quick', '--routines', '--no-tablespaces',
            '--host='.($connection['host'] ?? '127.0.0.1'), '--port='.($connection['port'] ?? 3306),
            '--user='.($connection['username'] ?? ''), (string) ($connection['database'] ?? ''),
        ], null, ['MYSQL_PWD' => (string) ($connection['password'] ?? '')], null, 1800);

        $output = gzopen($partial, 'wb1');
        $written = true;
        $dump->run(function (string $type, string $buffer) use ($dump, $output, &$written): void {
            if ($type === Process::OUT) {
                $written = $written && @gzwrite($output, $buffer) === strlen($buffer);
                // Process also keeps every chunk itself, spilling past 1 MB into an uncompressed temp file as large as
                // the database. Each chunk is already compressed above, so that copy is dropped as it arrives.
                $dump->clearOutput();
            }
        });
        $written = @gzclose($output) && $written;

        if (! $dump->isSuccessful() || ! $written || filesize($partial) < 200) {
            @unlink($partial);
            $this->error('Database backup failed: '.trim(! $written ? 'the server ran out of disk space while writing it.' : ($dump->getErrorOutput() ?: 'mysqldump wrote nothing.')));

            return self::FAILURE;
        }

        rename($partial, $file);
        chmod($file, 0640);
        $backups = glob($directory.'/database-*.sql.gz') ?: [];
        rsort($backups);
        array_map('unlink', array_slice($backups, max(1, (int) $this->option('keep'))));

        $this->info('Backed up to '.str_replace(base_path().'/', '', $file).' ('.number_format(filesize($file) / 1048576, 1).' MB).');

        return $this->uploadEncryptedCopy($file);
    }

    private function uploadEncryptedCopy(string $file): int
    {
        if (blank(config('filesystems.disks.backups.bucket'))) {
            $this->warn('No cloud copy: BACKUP_CLOUD_BUCKET is not set, so this backup exists on this server only.');

            return self::SUCCESS;
        }

        $encrypted = $file.'.enc';
        @unlink($encrypted);

        try {
            BackupCipher::fromConfig((string) config('hr.backup_key'))->encryptFile($file, $encrypted);

            $limit = (float) config('filesystems.disks.backups.limit_gb') * self::GIGABYTE;
            $size = (int) filesize($encrypted);

            if ($size > $limit) {
                throw new RuntimeException(sprintf(
                    'Not uploaded: this copy alone is %s GB, over the %s GB limit (BACKUP_CLOUD_LIMIT_GB). No earlier copy was deleted.',
                    $this->gigabytes($size), $this->gigabytes($limit),
                ));
            }

            $usedAfter = $this->makeRoomFor($size, $limit) + $size;

            $stream = fopen($encrypted, 'rb');

            try {
                Storage::disk('backups')->writeStream('database/'.basename($encrypted), $stream);
            } finally {
                fclose($stream);
            }
        } catch (Throwable $exception) {
            $this->error('Cloud copy failed: '.$exception->getMessage().' The local backup was kept.');

            if ($this->option('cloud-optional')) {
                $this->warn('Continuing with the local backup only (--cloud-optional).');

                return self::SUCCESS;
            }

            return self::FAILURE;
        } finally {
            @unlink($encrypted);
        }

        $this->info('Encrypted copy uploaded to the cloud as database/'.basename($encrypted).'.');
        $this->line('Cloud storage used: '.$this->gigabytes($usedAfter).' GB of the '.$this->gigabytes($limit).' GB limit.');

        return self::SUCCESS;
    }

    /** The newest backup on this server, when it was written within the given hours. */
    /**
     * Bytes that must be free before dumping: the last backup's size with a margin, since every older backup is kept
     * until the new one is complete.
     */
    private function spaceNeeded(string $directory): int
    {
        $sizes = array_map('filesize', glob($directory.'/database-*.sql.gz') ?: []);

        return $sizes === [] ? self::MINIMUM_FREE_BYTES : (int) max(self::MINIMUM_FREE_BYTES, max($sizes) * self::SPACE_MARGIN);
    }

    private function recentBackup(string $directory, float $hours): ?string
    {
        $backups = array_filter(glob($directory.'/database-*.sql.gz') ?: [], static fn (string $file): bool => filesize($file) >= 200);
        usort($backups, static fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));
        $newest = $backups[0] ?? null;

        return $newest !== null && time() - (int) filemtime($newest) <= $hours * 3600 ? $newest : null;
    }

    /**
     * Deletes the oldest cloud copies until a new one of this size fits under the limit, and returns the bytes left in
     * the bucket. One listing gives every size, so no file is read. Only this command's own copies are ever deleted;
     * their names start with the time they were taken, so name order is age order.
     */
    private function makeRoomFor(int $size, float $limit): int
    {
        $used = 0;
        $copies = [];

        foreach (Storage::disk('backups')->listContents('database', false) as $item) {
            if ($item instanceof FileAttributes) {
                $used += (int) $item->fileSize();
                if (preg_match('#^database/database-\d{8}-\d{6}\.sql\.gz\.enc$#', $item->path()) === 1) {
                    $copies[$item->path()] = (int) $item->fileSize();
                }
            }
        }
        ksort($copies);

        foreach ($copies as $path => $bytes) {
            if ($used + $size <= $limit) {
                break;
            }
            if (! Storage::disk('backups')->delete($path)) {
                throw new RuntimeException("Not uploaded: the older copy {$path} could not be deleted to make room (a bucket lock rule may still hold it).");
            }
            $used -= $bytes;
            $this->line("Deleted the older cloud copy {$path} to make room.");
        }

        if ($used + $size > $limit) {
            throw new RuntimeException(sprintf(
                'Not uploaded: other files keep the bucket at %s GB, so this copy would pass the %s GB limit (BACKUP_CLOUD_LIMIT_GB).',
                $this->gigabytes($used + $size), $this->gigabytes($limit),
            ));
        }

        return $used;
    }

    private function gigabytes(float|int $bytes): string
    {
        return number_format($bytes / self::GIGABYTE, 2);
    }
}
