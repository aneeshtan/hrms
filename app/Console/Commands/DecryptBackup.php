<?php

namespace App\Console\Commands;

use App\Security\BackupCipher;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Turns an encrypted cloud backup (database-*.sql.gz.enc, downloaded from the bucket) back into the gzip dump that
 * hr:backup-database wrote. It works anywhere the key is set (HR_BACKUP_KEY); on a fresh machine without a .env it
 * asks for the key without echoing it. --key still works but lands in the shell history and the process list, so it
 * is warned against.
 */
#[Signature('hr:backup-database:decrypt {file : Path to a downloaded .sql.gz.enc backup} {--key= : The HR_BACKUP_KEY value (discouraged: visible in the shell history; leave it off to be asked)}')]
#[Description('Decrypt a cloud database backup into a .sql.gz file next to it')]
class DecryptBackup extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $source = (string) $this->argument('file');

        if (! str_ends_with($source, '.enc')) {
            $this->error('Expected an encrypted backup ending in .enc.');

            return self::FAILURE;
        }

        $destination = substr($source, 0, -4);

        if (file_exists($destination)) {
            $this->error($destination.' already exists; move it away first.');

            return self::FAILURE;
        }

        try {
            BackupCipher::fromConfig($this->key())->decryptFile($source, $destination);
        } catch (RuntimeException $exception) {
            @unlink($destination);
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Decrypted to '.$destination.'. Restore it with: gunzip -c '.basename($destination).' | mysql <database>');

        return self::SUCCESS;
    }

    /**
     * The key, in order of preference: --key when given (kept for older notes, with a warning, since a command-line
     * value is visible in the shell history and to other processes), the configured HR_BACKUP_KEY, else a prompt
     * that does not echo what is typed.
     */
    private function key(): string
    {
        $fromOption = (string) $this->option('key');

        if ($fromOption !== '') {
            $this->warn('--key leaves the backup key in the shell history and the process list. Set HR_BACKUP_KEY instead, or leave --key off to be asked for it.');

            return $fromOption;
        }

        $configured = (string) config('hr.backup_key');

        if ($configured !== '') {
            return $configured;
        }

        return (string) $this->secret('HR_BACKUP_KEY (base64:...)');
    }
}
