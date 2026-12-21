<?php

namespace App\Console\Commands;

use App\Auth\SetupLinks;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('hr:user:setup-link {email : Email of an existing active account}')]
#[Description('Issue a new one-time setup link; completing it sets a new password and authenticator')]
class IssueSetupLink extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(SetupLinks $setupLinks): int
    {
        $user = User::query()->where('email', Str::lower(trim((string) $this->argument('email'))))->first();

        if ($user === null) {
            $this->error('No account uses that email.');

            return self::FAILURE;
        }

        if (! $user->is_active) {
            $this->error('That account is deactivated.');

            return self::FAILURE;
        }

        $link = $setupLinks->issue($user);

        $this->warn('Earlier setup links for this account no longer work. The current password and authenticator keep working until this link is completed.');
        $this->line($link);

        return self::SUCCESS;
    }
}
