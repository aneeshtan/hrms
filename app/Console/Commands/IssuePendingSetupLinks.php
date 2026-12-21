<?php

namespace App\Console\Commands;

use App\Team\TeamMembers;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('hr:user:setup-links')]
#[Description('Issue one setup link for every active person who has not finished password and authenticator setup')]
class IssuePendingSetupLinks extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(TeamMembers $team): int
    {
        $links = $team->issuePendingSetupLinks();
        $count = count($links);

        if ($count === 0) {
            $this->info('Everyone who can sign in has already finished setup.');

            return self::SUCCESS;
        }

        $this->warn(sprintf(
            '%d %s. Each link works once and expires in %d hours. Any unused setup link created for them earlier no longer works.',
            $count,
            $count === 1 ? 'person has not finished setup' : 'people have not finished setup',
            (int) config('hr.auth.setup_link_hours'),
        ));

        foreach ($links as $link) {
            $this->newLine();
            $this->line("{$link['name']} <{$link['email']}>");
            $this->line($link['setup_url']);
        }

        return self::SUCCESS;
    }
}
