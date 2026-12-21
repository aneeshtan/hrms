<?php

namespace Database\Seeders\HrmsDemo;

use App\Hr\Attendance\AttendanceSettings;
use App\Hr\Attendance\DoorStart;
use App\Hr\Checklists;
use App\Hr\Engage\Recognition;
use App\Hr\Exits\ExitRules;
use App\Hr\Helpdesk\RequestCategories;
use App\Hr\Hiring\Referrals;
use App\Hr\LeaveDesk;
use App\Hr\Setup\SetupGuide;
use App\Models\HrReportSchedule;
use App\Settings\SettingsStore;
use Illuminate\Support\Facades\DB;

/**
 * The settings an install that has been running for a year has made: leave allowances and rules, settlement rules by
 * country, checklists, office hours, door attendance, request categories, company values, the travel policy, referral
 * rules, the area opened to everyone, scheduled reports and the setup guide's marks. Each is saved through the
 * service that owns it, as the group HR director or the administrator.
 */
final class SettingsPart
{
    public function __construct(private readonly Demo $demo) {}

    public function run(): void
    {
        $demo = $this->demo;
        $admin = $demo->persona('admin');
        $chief = $demo->persona('chief');

        $leave = app(LeaveDesk::class);
        $leave->saveAllowances(25, 15, $chief, false, 10);
        $leave->saveRules(false, true, $chief);

        $exits = app(ExitRules::class);
        $exits->save('AE', ExitRules::UAE, $chief);
        $exits->save('SA', [
            'leave_basis' => 'gross', 'leave_divisor' => 365, 'notice_divisor' => 365, 'gratuity_basis' => 'gross', 'gratuity_divisor' => 365,
            'gratuity_tiers' => [['up_to_years' => 5, 'days_per_year' => 15], ['up_to_years' => null, 'days_per_year' => 30]],
            'gratuity_min_months' => 24, 'gratuity_cap_months' => null, 'resignation_reduces' => true,
        ], $chief);
        $exits->save('IN', [
            'leave_basis' => 'basic', 'leave_divisor' => 365, 'notice_divisor' => 365, 'gratuity_basis' => 'basic', 'gratuity_divisor' => 312,
            'gratuity_tiers' => [['up_to_years' => null, 'days_per_year' => 15]], 'gratuity_min_months' => 60, 'gratuity_cap_months' => null,
            'resignation_reduces' => false,
        ], $chief);
        $exits->save('GB', ExitRules::BLANK + ['leave_divisor' => 260], $chief);
        $exits->save('DE', ExitRules::BLANK + ['leave_divisor' => 260], $chief);
        $exits->save('SG', ExitRules::BLANK, $chief);
        $exits->setAutoDisable(true, $chief);

        app(Checklists::class)->saveTemplates(implode("\n", [
            'Signed offer letter and contract on file',
            'Passport, visa and national ID recorded with their expiry dates',
            'Work permit and medical insurance arranged where the country needs them',
            'Laptop, email account and system access ready',
            'Bank details given to Payroll',
            'Manager: First-week plan and introductions',
            'Manager: Goals set for the probation period',
            'Employee: Read and sign the group policies',
            'Employee: Complete the mandatory courses on Learning',
        ]), implode("\n", [
            'Resignation or termination letter on file',
            'Manager: Hand-over of work agreed',
            'Laptop, phone and access cards returned',
            'Advances and expenses cleared, final settlement calculated',
            'Work permit and insurance cancelled where they apply',
            'Exit interview held and the reason recorded',
            'Account disabled on the last working day',
            'Experience letter issued',
        ]), $chief);

        $hours = ['default' => ['start' => '09:00', 'end' => '18:00', 'grace' => 15, 'overtime_types' => ['labour'], 'overtime_grades' => '']];

        foreach ($demo->companies as $id => $company) {
            $hours[$id] = match ($company['business']) {
                'warehouse', 'site', 'facilities' => ['start' => '07:00', 'end' => '16:00', 'grace' => 10, 'overtime_types' => ['labour'], 'overtime_grades' => 'A, B, C'],
                'tech' => ['start' => '09:30', 'end' => '18:30', 'grace' => 30, 'overtime_types' => [], 'overtime_grades' => ''],
                default => ['start' => '', 'end' => ''],
            };
        }

        $hours[$demo->codes['MGT']] = ['start' => '08:30', 'end' => '17:30', 'grace' => 15, 'overtime_types' => ['labour'], 'overtime_grades' => 'A, B'];
        app(AttendanceSettings::class)->save($hours, true, $chief);
        app(SettingsStore::class)->set(DoorStart::SETTING, $demo->today->subDays(75)->toDateString(), $admin);

        app(RequestCategories::class)->save(RequestCategories::DEFAULTS, $chief);
        app(Recognition::class)->saveValues(['Customers first', 'One team', 'Own it', 'Do the right thing', 'Keep learning'], $chief);
        app(Referrals::class)->saveRules(10, 6, $chief);

        foreach (['hr_travel_zones', 'hr_travel_bands', 'hr_travel_rates'] as $table) {
            DB::table($table)->update(['is_example' => false]);
        }

        $demo->insert('hr_report_schedules', [
            $demo->row(HrReportSchedule::class, ['report_key' => 'monthly_headcount', 'frequency' => 'monthly', 'recipient_ids' => [$chief->id, $demo->personas['admin']], 'last_sent_on' => $demo->today->startOfMonth()->toDateString(), 'created_by' => $chief->id]),
            $demo->row(HrReportSchedule::class, ['report_key' => 'expiring_documents', 'frequency' => 'weekly', 'recipient_ids' => [$chief->id, $demo->personas['country']], 'last_sent_on' => $demo->today->subDays($demo->today->dayOfWeekIso - 1)->toDateString(), 'created_by' => $chief->id]),
        ]);

        $guide = app(SetupGuide::class);

        foreach (['access', 'holidays', 'pilot', 'bot', 'door'] as $step) {
            if ($guide->has($step)) {
                $guide->mark($step, SetupGuide::DONE, $admin);
            }
        }
    }
}
