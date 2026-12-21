<?php

namespace Database\Seeders;

use App\Hr\Access\HrScopes;
use App\Hr\LeaveDesk;
use Database\Seeders\HrmsDemo\ActivityPart;
use Database\Seeders\HrmsDemo\ApprovalsPart;
use Database\Seeders\HrmsDemo\CulturePart;
use Database\Seeders\HrmsDemo\Demo;
use Database\Seeders\HrmsDemo\IntegrationsPart;
use Database\Seeders\HrmsDemo\LeavePart;
use Database\Seeders\HrmsDemo\LinksPart;
use Database\Seeders\HrmsDemo\OfficePart;
use Database\Seeders\HrmsDemo\OrgPart;
use Database\Seeders\HrmsDemo\PayPart;
use Database\Seeders\HrmsDemo\PayrollEnginePart;
use Database\Seeders\HrmsDemo\ReportsPart;
use Database\Seeders\HrmsDemo\SettingsPart;
use Database\Seeders\HrmsDemo\ShiftsPart;
use Database\Seeders\HrmsDemo\StructurePart;
use Database\Seeders\HrmsDemo\TalentPart;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Testing\Fakes\NotificationFake;

/**
 * Fills an empty, freshly migrated database with Meridian Group, a made-up international group of about two thousand
 * people in six countries, for the HRMS demo (App\Demo\HrmsDemo). Every HR page then has something to show: a year of
 * leave, attendance, movements, leavers, hiring, appraisals, payroll, rewards, travel, learning, policies, requests and
 * recognition, built backwards from today so the demo never looks stale, and a Live office for four sites.
 *
 * The same day always gives the same data: the random source is seeded. Every account signs in with
 * OrgPart::PASSWORD and the authenticator secret of UserFactory::TWO_FACTOR_SECRET. Nothing is mailed and no file is
 * written: notices the services would send while the history is built are dropped, and each persona is then given a
 * handful of unread ones so the bell is alive.
 */
class HrmsDemoSeeder extends Seeder
{
    /** How many people are on staff today. The test runs a smaller group. */
    public static int $staff = 2000;

    /** @var list<string> Steps that could not be taken through a service, with the reason, from the last run. */
    public static array $skipped = [];

    /** @var array<string, float> Seconds each part took in the last run. */
    public static array $timings = [];

    /** The seed of the random source. */
    public const SEED = 20270103;

    public function run(): void
    {
        mt_srand(self::SEED);
        self::$skipped = [];
        self::$timings = [];
        $demo = new Demo(self::$staff, LeaveDesk::today());
        $notifications = Notification::getFacadeRoot();
        Notification::swap(new NotificationFake);

        try {
            foreach ([OrgPart::class, SettingsPart::class, LeavePart::class, ActivityPart::class, TalentPart::class, PayPart::class, PayrollEnginePart::class, CulturePart::class, OfficePart::class, IntegrationsPart::class, LinksPart::class, ReportsPart::class, StructurePart::class, ApprovalsPart::class, ShiftsPart::class] as $part) {
                $started = microtime(true);
                $builder = new $part($demo);
                DB::transaction(fn () => $builder->run());
                app(HrScopes::class)->forget();
                self::$skipped = [...self::$skipped, ...($builder->skipped ?? [])];
                self::$timings[class_basename($part)] = round(microtime(true) - $started, 2);
            }
        } finally {
            Notification::swap($notifications);
        }

        DB::transaction(fn () => (new CulturePart($demo))->notices());
    }
}
