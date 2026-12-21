<?php

namespace App\Console\Commands;

use App\Hr\Exits\AccessRemoval;
use App\Hr\LeaveDesk;
use Illuminate\Console\Command;

class DisableExitedAccounts extends Command
{
    protected $signature = 'hr:exits';

    protected $description = 'Disable the accounts of people whose last working day has passed, when HR has turned that on';

    public function handle(AccessRemoval $removal): int
    {
        $disabled = $removal->run(LeaveDesk::today());
        $this->info($disabled.' account'.($disabled === 1 ? '' : 's').' disabled.');

        return self::SUCCESS;
    }
}
