<?php

namespace App\Console\Commands;

use App\Security\BackupCipher;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('hr:backup-key:generate')]
#[Description('Generate a HR_BACKUP_KEY for encrypting the cloud copies of the database')]
class GenerateBackupKey extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->line('Set this in the server .env:');
        $this->newLine();
        $this->line('HR_BACKUP_KEY='.BackupCipher::generateKey());
        $this->newLine();
        $this->warn('Keep a copy of this key somewhere other than the server, such as a password manager. Without it, the cloud backups cannot be restored.');

        return self::SUCCESS;
    }
}
