<?php

namespace App\Console\Commands;

use App\Hr\HrAlerts;
use App\Hr\LeaveDesk;
use Illuminate\Console\Command;

class SendHrAlerts extends Command
{
    protected $signature = 'hr:alerts';

    protected $description = 'Warn in the bell about staff documents close to expiry and probations about to end';

    public function handle(HrAlerts $alerts): int
    {
        $raised = $alerts->send(LeaveDesk::today());
        $this->info($raised.' HR warning'.($raised === 1 ? '' : 's').' raised.');

        return self::SUCCESS;
    }
}
