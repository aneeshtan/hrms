<?php

namespace App\Console\Commands;

use App\Hr\Helpdesk\RequestDesk;
use Illuminate\Console\Command;

class SendHrRequestEscalations extends Command
{
    protected $signature = 'hr:request-escalations';

    protected $description = 'Tell the handlers once about each HR request past its first-reply or resolution target, and close requests resolved over a week ago';

    public function handle(RequestDesk $desk): int
    {
        $raised = $desk->escalate();
        $closed = $desk->closeSettled();
        $this->info($raised.' late target'.($raised === 1 ? '' : 's').' raised, '.$closed.' settled request'.($closed === 1 ? '' : 's').' closed.');

        return self::SUCCESS;
    }
}
