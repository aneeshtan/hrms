<?php

namespace App\Console\Commands;

use App\Hr\Approvals\Escalations;
use Illuminate\Console\Command;

class SendHrApprovalReminders extends Command
{
    protected $signature = 'hr:approval-reminders';

    protected $description = 'Remind managers of requests waiting for their decision, and escalate those waiting too long, where HR turned this on';

    public function handle(Escalations $escalations): int
    {
        $done = $escalations->run();
        $this->info($done['reminded'].' reminder'.($done['reminded'] === 1 ? '' : 's').' sent, '.$done['escalated'].' item'.($done['escalated'] === 1 ? '' : 's').' escalated.');

        return self::SUCCESS;
    }
}
