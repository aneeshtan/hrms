<?php

namespace App\Console\Commands;

use App\Hr\LeaveDesk;
use App\Hr\Reports\Builder\ScheduledReports;
use Illuminate\Console\Command;

class RunHrSavedReports extends Command
{
    protected $signature = 'hr:saved-reports';

    protected $description = 'Run the saved HR reports that are due on their schedule, keep each result as a file for its owner and tell them in the bell; delete files past their keeping time';

    public function handle(ScheduledReports $reports): int
    {
        $pruned = $reports->prune();

        $made = $reports->runDue(LeaveDesk::today());
        $this->info($made.' report file'.($made === 1 ? '' : 's').' made, '.$pruned.' old file'.($pruned === 1 ? '' : 's').' deleted.');

        return self::SUCCESS;
    }
}
