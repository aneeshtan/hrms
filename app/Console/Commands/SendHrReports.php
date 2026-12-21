<?php

namespace App\Console\Commands;

use App\Hr\LeaveDesk;
use App\Hr\Reports\ReportSchedules;
use Illuminate\Console\Command;

class SendHrReports extends Command
{
    protected $signature = 'hr:reports';

    protected $description = 'Tell the people on each HR report schedule that this week\'s or this month\'s report is ready (bell only)';

    public function handle(ReportSchedules $schedules): int
    {
        $sent = $schedules->sendDue(LeaveDesk::today());
        $this->info($sent.' report notice'.($sent === 1 ? '' : 's').' sent.');

        return self::SUCCESS;
    }
}
