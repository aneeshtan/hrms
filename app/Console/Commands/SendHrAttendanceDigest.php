<?php

namespace App\Console\Commands;

use App\Hr\Attendance\AttendanceDigest;
use App\Hr\LeaveDesk;
use Illuminate\Console\Command;

class SendHrAttendanceDigest extends Command
{
    protected $signature = 'hr:attendance-digest';

    protected $description = 'Tell HR and managers in the bell about yesterday\'s attendance, unless an import already did';

    public function handle(AttendanceDigest $digest): int
    {
        $told = $digest->sendFor(LeaveDesk::today()->subDay());
        $this->info($told === 0 ? 'No digest sent: already sent, or no scanner data for yesterday.' : 'Attendance digest sent to '.$told.' '.($told === 1 ? 'person' : 'people').'.');

        return self::SUCCESS;
    }
}
