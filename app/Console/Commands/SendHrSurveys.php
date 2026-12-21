<?php

namespace App\Console\Commands;

use App\Hr\Engage\Surveys;
use App\Hr\LeaveDesk;
use Illuminate\Console\Command;

class SendHrSurveys extends Command
{
    protected $signature = 'hr:surveys';

    protected $description = 'Send the onboarding surveys due at day 30 and day 90 after joining, and the exit survey to people leaving';

    public function handle(Surveys $surveys): int
    {
        $sent = $surveys->sendDue(LeaveDesk::today());
        $this->info($sent.' survey'.($sent === 1 ? '' : 's').' sent.');

        return self::SUCCESS;
    }
}
