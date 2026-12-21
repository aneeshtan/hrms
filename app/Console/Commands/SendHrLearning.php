<?php

namespace App\Console\Commands;

use App\Hr\Learning\Assignments;
use App\Hr\LeaveDesk;
use Illuminate\Console\Command;

class SendHrLearning extends Command
{
    protected $signature = 'hr:learning';

    protected $description = 'Assign mandatory, first-week and renewal courses, and remind people in the bell about overdue courses';

    public function handle(Assignments $assignments): int
    {
        $result = $assignments->run(LeaveDesk::today());
        $this->info($result['assigned'].' course '.($result['assigned'] === 1 ? 'assignment' : 'assignments').' made, '.$result['reminded'].' overdue '.($result['reminded'] === 1 ? 'reminder' : 'reminders').' sent.');

        return self::SUCCESS;
    }
}
