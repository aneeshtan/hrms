<?php

namespace App\Console\Commands;

use App\Hr\LeaveDesk;
use App\Hr\Policies\PolicyReminders;
use Illuminate\Console\Command;

class SendHrPolicyReminders extends Command
{
    protected $signature = 'hr:policy-reminders';

    protected $description = 'Remind people in the bell about policies waiting for their signature, and tell new joiners their policy pack is ready';

    public function handle(PolicyReminders $reminders): int
    {
        $told = $reminders->send(LeaveDesk::today());
        $this->info($told.' '.($told === 1 ? 'person' : 'people').' reminded about policies.');

        return self::SUCCESS;
    }
}
