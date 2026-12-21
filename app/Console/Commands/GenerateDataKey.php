<?php

namespace App\Console\Commands;

use App\Security\DataVault;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('hr:data-key:generate {id : Short key identifier, e.g. 2026a (letters, digits, dash, underscore)}')]
#[Description('Generate a data vault key entry for HR_DATA_KEYS')]
class GenerateDataKey extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $id = (string) $this->argument('id');

        if (! DataVault::validKeyId($id)) {
            $this->error('The key id may only contain letters, digits, dashes and underscores (max 32).');

            return self::FAILURE;
        }

        $this->line('Append this entry to HR_DATA_KEYS (comma-separated) and set HR_DATA_KEY_ID='.$id.':');
        $this->newLine();
        $this->line($id.':base64:'.base64_encode(random_bytes(32)));
        $this->newLine();
        $this->warn('Keep a copy of this key somewhere other than the server and its backups. Without it, encrypted data cannot be recovered.');
        $this->warn('Keep older keys listed until php artisan hr:data-key:rotate reports nothing left to re-encrypt.');

        return self::SUCCESS;
    }
}
