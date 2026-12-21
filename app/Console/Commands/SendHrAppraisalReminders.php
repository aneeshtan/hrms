<?php

namespace App\Console\Commands;

use App\Hr\LeaveDesk;
use App\Hr\Performance\AppraisalReminders;
use Illuminate\Console\Command;

class SendHrAppraisalReminders extends Command
{
    protected $signature = 'hr:appraisal-reminders';

    protected $description = 'Remind people in the bell about appraisal steps due in 7, 3 or 1 days, once each';

    public function handle(AppraisalReminders $reminders): int
    {
        $sent = $reminders->send(LeaveDesk::today());
        $this->info($sent.' appraisal '.($sent === 1 ? 'reminder' : 'reminders').' sent.');

        return self::SUCCESS;
    }
}
