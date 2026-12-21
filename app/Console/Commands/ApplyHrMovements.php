<?php

namespace App\Console\Commands;

use App\Hr\LeaveDesk;
use App\Hr\Movements\Movements;
use Illuminate\Console\Command;

class ApplyHrMovements extends Command
{
    protected $signature = 'hr:apply-movements';

    protected $description = 'Apply approved staff movements (transfers, promotions, pay changes, rehires) whose effective date has come';

    public function handle(Movements $movements): int
    {
        $result = $movements->applyDue(LeaveDesk::today());
        $this->info($result['applied'].' '.($result['applied'] === 1 ? 'movement' : 'movements').' applied.');

        foreach ($result['failed'] as $problem) {
            $this->error($problem);
        }

        return $result['failed'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
