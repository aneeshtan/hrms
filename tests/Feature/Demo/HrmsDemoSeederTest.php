<?php

namespace Tests\Feature\Demo;

use App\Auth\Role;
use App\Hr\Assets\Assets;
use App\Hr\HrAccess;
use App\Hr\LeaveDesk;
use App\Hr\Org\Positions;
use App\Hr\Probation\Probations;
use App\Models\EmployeeProfile;
use App\Models\HrApprovalDelegation;
use App\Models\HrAsset;
use App\Models\HrAttendanceDay;
use App\Models\HrCompany;
use App\Models\HrLoan;
use App\Models\HrPayrollRun;
use App\Models\HrPayrollRunLine;
use App\Models\HrPayStructure;
use App\Models\HrPosition;
use App\Models\HrProbationReview;
use App\Models\HrSavedReport;
use App\Models\OfficeLayout;
use App\Models\User;
use Database\Seeders\HrmsDemoSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The HRMS demo's sample group: the personas can sign in and see what their access allows, the headcount is what was
 * asked for, every main HR page opens for the people who use it, and nothing of the default brand is in the data.
 * The seeder runs once, on a smaller group, for all the checks.
 */
class HrmsDemoSeederTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const STAFF = 150;

    /** @var array<string, array{role: Role}> */
    private const PERSONAS = [
        'admin@meridian.example' => ['role' => Role::Administrator],
        'chief.hr@meridian.example' => ['role' => Role::HumanResources],
        'hr.uae@meridian.example' => ['role' => Role::HumanResources],
        'hr.riyadh@meridian.example' => ['role' => Role::HumanResources],
        'gm.uk@meridian.example' => ['role' => Role::Manager],
        'manager@meridian.example' => ['role' => Role::Manager],
        'employee@meridian.example' => ['role' => Role::Employee],
    ];

    /** @var array<string, list<string>> The pages each persona opens, by route name. */
    private const PAGES = [
        'hr.index' => ['admin', 'chief.hr', 'hr.uae', 'hr.riyadh', 'gm.uk', 'manager', 'employee'],
        'hr.people.index' => ['chief.hr', 'hr.uae', 'gm.uk'],
        'hr.organisation.index' => ['chief.hr'],
        'hr.reports.index' => ['chief.hr', 'gm.uk'],
        'hr.attendance.index' => ['chief.hr', 'hr.uae', 'manager', 'employee'],
        'hr.calendar.index' => ['chief.hr', 'gm.uk', 'manager'],
        'hr.payroll.index' => ['chief.hr'],
        'hr.performance.index' => ['chief.hr', 'manager', 'employee'],
        'hr.hiring.index' => ['chief.hr', 'hr.riyadh'],
        'hr.exits.index' => ['chief.hr', 'hr.uae'],
        'hr.movements.index' => ['chief.hr', 'hr.uae'],
        'hr.travel.index' => ['chief.hr', 'employee'],
        'hr.learning.index' => ['chief.hr', 'employee'],
        'hr.policies.index' => ['chief.hr', 'employee'],
        'hr.requests.index' => ['chief.hr', 'employee'],
        'hr.surveys.index' => ['chief.hr', 'employee'],
        'hr.recognition.index' => ['chief.hr', 'employee'],
        'hr.rewards.index' => ['chief.hr'],
        'hr.setup.index' => ['admin'],
        'hr.office.index' => ['admin', 'chief.hr', 'hr.uae', 'gm.uk', 'manager', 'employee'],
        'hr.org-chart.index' => ['chief.hr', 'gm.uk', 'manager', 'employee'],
        'hr.organisation.positions.index' => ['chief.hr', 'hr.uae'],
        'hr.organisation.assets.index' => ['chief.hr', 'hr.uae'],
        'hr.movements.probation.index' => ['chief.hr', 'hr.uae'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        HrmsDemoSeeder::$staff = self::STAFF;
        $this->seed(HrmsDemoSeeder::class);
    }

    private function persona(string $who): User
    {
        $email = str_contains($who, '@') ? $who : $who.'@meridian.example';

        return User::query()->where('email', $email)->firstOrFail();
    }

    public function test_the_demo_group_is_ready_to_show(): void
    {
        foreach (self::PERSONAS as $email => $expected) {
            $user = $this->persona($email);
            $this->assertTrue($user->is_active, "{$email} is not active.");
            $this->assertTrue($user->hasCompletedSetup(), "{$email} has not completed setup.");
            $this->assertSame($expected['role'], $user->role, "{$email} has the wrong role.");
        }

        $this->assertSame('Priya Nair', $this->persona('chief.hr')->name);
        $this->assertSame(8, User::query()->where('reports_to_id', $this->persona('manager')->id)->where('is_active', true)->count());
        $this->assertSame($this->persona('manager')->id, $this->persona('employee')->reports_to_id);

        $this->assertScopes();

        $active = User::query()->where('is_active', true)->count();
        $this->assertEqualsWithDelta(self::STAFF, $active, 3);
        $this->assertGreaterThan(0, User::query()->where('is_active', false)->count());
        $this->assertSame($active, EmployeeProfile::query()->whereNull('left_on')->count());

        $this->assertSame([], HrmsDemoSeeder::$skipped, 'Some steps of the seeder were refused by a service.');
        $headOffice = HrPayrollRun::query()->whereNotNull('payslips_released_at')->sole();
        $this->assertSame(1, HrLoan::query()->where('status', HrLoan::ACTIVE)->count());
        $this->assertGreaterThan(0, HrPayStructure::query()->count());
        $chiefPayslip = HrPayrollRunLine::query()->where('run_id', $headOffice->id)->where('user_id', $this->persona('chief.hr')->id)->sole();
        $this->actingAsStaff($this->persona('chief.hr'))->get(route('hr.payslips.show', $chiefPayslip))->assertOk()->assertSee('Net pay');
        $this->actingAsStaff($this->persona('employee'))->get(route('hr.payslips.show', $chiefPayslip))->assertForbidden();
        $this->assertNoDefaultBrand();
        $this->assertPagesOpen();
        $this->assertLiveOffice();
        $this->assertStructure();
        $this->assertSavedReports();
        $this->assertApprovals();
    }

    /** Approvals: the manager persona's delegate decides for her this week, and Meridian Gulf Trading has a two-step leave rule. */
    private function assertApprovals(): void
    {
        $delegation = HrApprovalDelegation::query()->sole();
        $this->assertSame($this->persona('manager')->id, $delegation->delegator_id);
        $this->assertTrue($delegation->isActiveOn(LeaveDesk::today()));

        $trading = HrCompany::query()->where('employee_no_prefix', 'MGT')->sole();
        $this->actingAsStaff($this->persona('chief.hr'))->get(route('hr.leave-rules.approvals', ['company' => $trading->id]))->assertOk()
            ->assertSee('1. Line manager; 2. Department head, for leave of more than 5 days.')->assertSee('Delegations (1)');
    }

    /** Saved reports: group HR's pinned leave report fills a dashboard tile, and the UAE's scheduled one is listed. */
    private function assertSavedReports(): void
    {
        $this->assertSame(3, HrSavedReport::query()->count());
        $this->actingAsStaff($this->persona('chief.hr'))->get(route('hr.reports.dashboard'))->assertOk()
            ->assertSee('Leave days by department this year')->assertSee('Sum of days');
        $this->actingAsStaff($this->persona('hr.uae'))->get(route('hr.reports.custom.index'))->assertOk()
            ->assertSee('Documents expiring in the next 90 days')->assertSee('Every Monday')->assertSee('Leave days by department this year');
        $this->actingAsStaff($this->persona('hr.riyadh'))->get(route('hr.reports.dashboard'))->assertOk()->assertSee('Headcount by department');
    }

    /**
     * The Live office: group HR opens any site, with people seated and coming in; HR for a country is refused a site
     * outside it; an employee sees the floor plan of their own unit but not who is in today.
     */
    private function assertLiveOffice(): void
    {
        $sites = HrCompany::query()->whereIn('id', OfficeLayout::query()->whereNotNull('company_id')->pluck('company_id'))->get()->keyBy('employee_no_prefix');
        $this->assertSame(['MGH', 'MGT', 'MSA', 'MTI', 'MUK'], $sites->keys()->sort()->values()->all(), 'Five sites have a saved floor plan.');

        $head = $sites['MGT'];
        $chief = $this->persona('chief.hr');
        $this->actingAsStaff($chief)->get(route('hr.office.index', ['company' => $sites['MUK']->id]))->assertOk()->assertSee('id="office-today"', false);
        $today = $this->actingAsStaff($chief)->getJson(route('hr.office.today', $head->id))->assertOk()->json('data');
        $seated = array_filter($today['people'], fn (array $person): bool => $person['seat_id'] !== null);
        $this->assertGreaterThan(20, count($seated));
        $this->assertTrue(HrAttendanceDay::query()->whereDate('work_date', $today['date'])->exists(), 'Door scans are seeded for the day the demo is built.');
        $this->assertGreaterThanOrEqual(1, $today['summary']['trip'], 'Someone at the head office is travelling today.');

        $uae = $this->persona('hr.uae');
        $this->actingAsStaff($uae)->getJson(route('hr.office.today', $head->id))->assertOk();
        $this->actingAsStaff($uae)->getJson(route('hr.office.today', $sites['MUK']->id))->assertForbidden();
        $this->actingAsStaff($uae)->getJson(route('hr.office.plan.show', $sites['MUK']->id))->assertForbidden();

        $employee = $this->persona('employee');
        $own = $employee->employeeProfile->company_id;
        $this->actingAsStaff($employee)->get(route('hr.office.index'))->assertOk()->assertDontSee('id="office-today"', false)->assertSee(route('hr.office.plan.show', $own), false);
        $this->actingAsStaff($employee)->getJson(route('hr.office.plan.show', $own))->assertOk();
        $this->actingAsStaff($employee)->getJson(route('hr.office.today', $own))->assertForbidden();
    }

    /** Positions with vacancies, assets issued and one still out with a leaver, and two probations due. */
    private function assertStructure(): void
    {
        $chief = $this->persona('chief.hr');
        $positions = app(Positions::class);
        $vacancies = HrPosition::query()->get()->sum(fn (HrPosition $position): int => $positions->vacancies($position));
        $this->assertGreaterThan(0, HrPosition::query()->count());
        $this->assertGreaterThan(0, $vacancies, 'Some positions have a vacant seat.');
        $this->assertGreaterThan(0, EmployeeProfile::query()->whereNotNull('position_id')->count());

        $this->assertGreaterThan(20, HrAsset::query()->where('status', HrAsset::ISSUED)->count());
        $this->assertGreaterThanOrEqual(1, (int) app(Assets::class)->heldByLeavers(HrAsset::query())->distinct()->count('holder_id'), 'A leaver still holds assets.');
        $this->actingAsStaff($chief)->get(route('hr.organisation.assets.index', ['show' => 'leavers']))->assertOk()->assertSee('Leaver');

        $this->assertCount(2, HrProbationReview::query()->get());
        $due = app(Probations::class)->due($chief);
        $this->assertGreaterThanOrEqual(2, $due->count());
        $this->assertSame(2, $due->filter(fn (array $row): bool => $row['review'] !== null)->count());
        $waiting = HrProbationReview::query()->where('status', HrProbationReview::WAITING_HR)->sole();
        $this->actingAsStaff($chief)->get(route('hr.movements.probation.show', $waiting))->assertOk()->assertSee('Approve: confirm');
    }

    private function assertScopes(): void
    {
        $access = app(HrAccess::class);
        $chief = $this->persona('chief.hr');
        $uae = $this->persona('hr.uae');
        $riyadh = $this->persona('hr.riyadh');
        $uk = $this->persona('gm.uk');
        $inCountry = fn (string $country): User => User::query()->where('is_active', true)
            ->whereHas('employeeProfile.company', fn ($company) => $company->where('country', $country))
            ->whereNotIn('id', [$uae->id, $riyadh->id])->firstOrFail();
        $emirati = $inCountry('AE');
        $saudi = $inCountry('SA');

        $this->assertTrue($access->managesGroup($chief));
        $this->assertTrue($access->managesPerson($uae, $emirati));
        $this->assertFalse($access->managesPerson($uae, $saudi));
        $this->assertTrue($access->seesPayOf($uae, $emirati));
        $this->assertTrue($access->managesPerson($riyadh, $saudi) || ! $saudi->employeeProfile?->company_id);
        $this->assertFalse($access->seesPayOf($riyadh, $saudi));
        $this->assertTrue($access->isViewer($uk));
        $this->assertFalse($access->manages($uk));
    }

    private function assertNoDefaultBrand(): void
    {
        $checks = [
            'users' => ['name', 'email'],
            'hr_companies' => ['name', 'city'],
            'employee_profiles' => ['designation', 'work_email', 'exit_reason'],
            'departments' => ['name'],
            'hr_holidays' => ['name'],
            'leave_requests' => ['reason', 'decision_note'],
            'hr_requisitions' => ['title', 'location'],
            'hr_candidates' => ['name', 'email'],
            'hr_courses' => ['title', 'summary'],
            'hr_policies' => ['title', 'summary'],
            'hr_announcements' => ['title', 'body'],
            'hr_thanks' => ['message'],
            'hr_surveys' => ['title', 'intro'],
            'hr_travel_requests' => ['purpose', 'city'],
            'hr_expense_claims' => ['title'],
            'settings' => ['value'],
        ];

        foreach ($checks as $table => $columns) {
            foreach ($columns as $column) {
                foreach (['example company'] as $word) {
                    $this->assertSame(0, DB::table($table)->whereRaw('LOWER('.$column.') LIKE ?', ['%'.$word.'%'])->count(), "{$table}.{$column} mentions {$word}.");
                }
            }
        }
    }

    private function assertPagesOpen(): void
    {
        $failures = [];

        foreach (self::PAGES as $route => $people) {
            foreach ($people as $who) {
                $user = $this->persona($who);
                $response = $this->actingAsStaff($user)->get(route($route));

                if ($response->status() !== 200) {
                    $failures[] = $route.' as '.$who.': '.$response->status().' '.$this->describe($response->exception);
                }
            }
        }

        $this->assertSame([], $failures);
    }

    /** The exception's class and message, and the first places in the application's own code it passed through. */
    private function describe(?\Throwable $exception): string
    {
        if ($exception === null) {
            return '';
        }

        $frames = array_filter($exception->getTrace(), fn (array $frame): bool => str_contains($frame['file'] ?? '', '/app/') || str_contains($frame['file'] ?? '', '/resources/views/') || str_contains($frame['file'] ?? '', '/storage/framework/views/'));
        $places = array_map(fn (array $frame): string => str_replace(base_path().'/', '', $frame['file']).':'.$frame['line'], array_slice(array_values($frames), 0, 4));

        return get_class($exception).': '.$exception->getMessage().' at '.($places === [] ? $exception->getFile().':'.$exception->getLine() : implode(' < ', $places));
    }
}
