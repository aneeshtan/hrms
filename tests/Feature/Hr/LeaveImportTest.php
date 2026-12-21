<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\LeaveImport\PastLeave;
use App\Hr\LeaveStatus;
use App\Models\AuditLog;
use App\Models\EmployeeProfile;
use App\Models\HrCompany;
use App\Models\HrLeaveImport;
use App\Models\HrPayrollRun;
use App\Models\LeaveAdjustment;
use App\Models\LeaveRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Loading past leave from a CSV file: checked first, saved as approved imported leave, and undone as a whole. */
class LeaveImportTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $otherHr;

    private User $person;

    private User $other;

    private HrCompany $company;

    protected function setUp(): void
    {
        parent::setUp();

        // Tuesday 15 December 2026 in Dubai. Monday 5 October 2026 starts a plain working week.
        $this->travelTo(CarbonImmutable::parse('2026-12-15 06:00:00', 'UTC'));

        $this->company = HrCompany::factory()->create(['name' => 'Westwind Gulf']);
        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR', 'email' => 'hana@example.test']);
        $this->otherHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Huda HR', 'email' => 'huda@example.test']);
        $this->person = User::factory()->role(Role::Employee)->create(['name' => 'Sami Staff', 'email' => 'sami@example.test']);
        $this->other = User::factory()->role(Role::Employee)->create(['name' => 'Omar Other', 'email' => 'omar@example.test']);

        foreach ([$this->hr, $this->otherHr, $this->person, $this->other] as $index => $user) {
            EmployeeProfile::factory()->create(['user_id' => $user->id, 'company_id' => $this->company->id, 'employee_no' => 'AE'.($index + 1), 'joined_on' => '2026-09-01']);
        }
    }

    /** @param  list<string>  $lines */
    private function check(array $lines, ?User $as = null): TestResponse
    {
        $file = UploadedFile::fake()->createWithContent('past-leave.csv', implode("\r\n", [implode(',', PastLeave::COLUMNS), ...$lines])."\r\n");

        return $this->actingAsStaff($as ?? $this->hr)->post(route('hr.leave-import.check'), ['file' => $file]);
    }

    /** @param  list<string>  $lines */
    private function checkAndSave(array $lines, ?User $as = null): TestResponse
    {
        $token = $this->check($lines, $as)->assertOk()->viewData('token');
        $this->assertNotNull($token);

        return $this->actingAsStaff($as ?? $this->hr)->post(route('hr.leave-import.save'), ['token' => $token]);
    }

    /**
     * The problems of each checked row, by row number.
     *
     * @return array<int, string>
     */
    private function problems(TestResponse $response): array
    {
        $checked = $response->assertOk()->viewData('checked');

        return collect($checked['rows'])->mapWithKeys(fn (array $row): array => [$row['row'] => implode(' ', $row['problems'])])->all();
    }

    private function annualTaken(User $user): float
    {
        return app(LeaveDesk::class)->balance($user->fresh(), 2026)['annual']['taken'];
    }

    public function test_the_page_and_its_actions_are_for_hr_only(): void
    {
        $import = HrLeaveImport::factory()->create(['imported_by' => $this->hr->id]);

        $this->actingAsStaff($this->person)->get(route('hr.leave-import.index'))->assertForbidden();
        $this->actingAsStaff($this->person)->get(route('hr.leave-import.template'))->assertForbidden();
        $this->check(['sami@example.test,,annual,2026-10-05,2026-10-05,,'], $this->person)->assertForbidden();
        $this->actingAsStaff($this->person)->post(route('hr.leave-import.save'), ['token' => str_repeat('a', 40)])->assertForbidden();
        $this->actingAsStaff($this->person)->delete(route('hr.leave-import.undo', $import))->assertForbidden();
        $this->actingAsStaff($this->hr)->delete('/hr/leave-import/999999')->assertNotFound();

        $this->actingAsStaff($this->hr)->get(route('hr.leave-import.index'))
            ->assertOk()
            ->assertSee('Import past leave')
            ->assertSee('Download template')
            ->assertSee('maternity')
            ->assertSee('Latest imports');

        $this->actingAsStaff($this->hr)->get(route('hr.leave-rules.index'))->assertOk()->assertSee(route('hr.leave-import.index'), false);
    }

    public function test_the_template_is_a_csv_with_the_columns(): void
    {
        $response = $this->actingAsStaff($this->hr)->get(route('hr.leave-import.template'))->assertOk();

        $this->assertSame("\u{FEFF}email,employee_no,leave_type,from,to,half_day,note\r\n", $response->streamedContent());
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));
    }

    public function test_the_check_lists_each_problem_by_row_and_saves_nothing(): void
    {
        $inactive = User::factory()->role(Role::Employee)->inactive()->create(['email' => 'gone@example.test']);
        LeaveRequest::factory()->approved()->create(['user_id' => $this->other->id, 'starts_on' => '2026-10-12', 'ends_on' => '2026-10-13', 'days' => 2]);
        LeaveRequest::factory()->create(['user_id' => $this->other->id, 'starts_on' => '2026-10-20', 'ends_on' => '2026-10-20', 'days' => 1, 'status' => LeaveStatus::Declined]);

        $response = $this->check([
            'nobody@example.test,,annual,2026-10-05,2026-10-05,,',
            'gone@example.test,,annual,2026-10-05,2026-10-05,,',
            'sami@example.test,,holiday,2026-10-05,2026-10-05,,',
            'sami@example.test,,annual,2026-10-09,2026-10-05,,',
            'sami@example.test,,annual,2026-12-14,2026-12-16,,',
            'sami@example.test,,annual,2026-08-27,2026-08-28,,',
            'omar@example.test,,annual,2026-10-13,2026-10-14,,',
            'omar@example.test,,sick,2026-10-20,2026-10-20,,',
            'sami@example.test,,annual,2026-11-02,2026-11-04,,',
            'sami@example.test,,sick,2026-11-04,2026-11-04,,',
            'hana@example.test,,annual,2026-10-05,2026-10-05,,',
            ',,annual,2026-10-05,2026-10-05,,',
            'sami@example.test,,comp_off,2026-10-05,2026-10-05,,',
            'sami@example.test,,annual,2026-10-26,2026-10-27,pm,',
        ]);

        $problems = $this->problems($response);

        $this->assertStringContainsString('No HRMS account', $problems[2]);
        $this->assertStringContainsString('disabled', $problems[3]);
        $this->assertStringContainsString('"holiday" is not a kind of leave open to Sami Staff', $problems[4]);
        $this->assertStringContainsString('to is before from', $problems[5]);
        $this->assertStringContainsString('after today', $problems[6]);
        $this->assertStringContainsString('before Sami Staff joined', $problems[7]);
        $this->assertStringContainsString('Overlaps leave already on file', $problems[8]);
        $this->assertSame('', $problems[9], 'A declined request does not block the dates.');
        $this->assertSame('', $problems[10]);
        $this->assertStringContainsString('Overlaps row 10 of this file', $problems[11]);
        $this->assertStringContainsString('Ask another HR holder', $problems[12]);
        $this->assertStringContainsString('email or employee number', $problems[13]);
        $this->assertStringContainsString('Comp off', $problems[14]);
        $this->assertStringContainsString('half day is for a single date', $problems[15]);

        $response->assertSee('Nothing can be saved while a row has a problem');
        $this->assertNull($response->viewData('token'));
        $this->assertSame(1, LeaveRequest::query()->where('status', LeaveStatus::Approved->value)->count());
        $this->assertSame(0, HrLeaveImport::query()->count());
        $this->assertNotNull($inactive->id);
    }

    public function test_saving_creates_approved_imported_leave_that_lowers_the_balance_without_notices(): void
    {
        Notification::fake();
        $this->assertSame(0.0, $this->annualTaken($this->person));

        $this->checkAndSave([
            'sami@example.test,,annual,2026-10-05,2026-10-09,,Family visit',
            ',AE4,annual,05/11/2026,06/11/2026,,',
            'sami@example.test,,sick,2026-11-10,2026-11-10,,',
        ])->assertRedirect(route('hr.leave-import.index'))->assertSessionHas('hr_status');

        $import = HrLeaveImport::query()->sole();
        $this->assertSame($this->hr->id, $import->imported_by);
        $this->assertSame(3, $import->requests);
        $this->assertSame(2, $import->people);
        $this->assertSame(8.0, $import->days);

        $requests = LeaveRequest::query()->where('leave_import_id', $import->id)->orderBy('id')->get();
        $this->assertCount(3, $requests);

        foreach ($requests as $request) {
            $this->assertSame(LeaveStatus::Approved, $request->status);
            $this->assertSame($this->hr->id, $request->decided_by);
            $this->assertNotNull($request->decided_at);
            $this->assertTrue($request->isImported());
        }

        $this->assertSame(5.0, $requests[0]->days);
        $this->assertSame('Family visit', $requests[0]->reason);
        $this->assertSame($this->other->id, $requests[1]->user_id);
        $this->assertSame('2026-11-05', $requests[1]->starts_on->toDateString());

        $this->assertSame(5.0, $this->annualTaken($this->person));
        $this->assertSame(1.0, app(LeaveDesk::class)->balance($this->person->fresh(), 2026)['sick']['taken']);
        $this->assertSame(2.0, $this->annualTaken($this->other));

        Notification::assertNothingSent();

        $audit = AuditLog::query()->where('action', 'hr_leave_imported')->sole();
        $this->assertSame($this->hr->id, $audit->user_id);
        $this->assertSame(3, $audit->after['requests']);
        $this->assertEqualsCanonicalizing($requests->pluck('id')->all(), $audit->context['request_ids']);

        $this->actingAsStaff($this->hr)->get(route('hr.leave-import.index'))->assertOk()->assertSee('Undo this import');
        $this->actingAsStaff($this->person)->get(route('hr.index'))->assertOk()->assertSee('Imported from a file of past leave');
    }

    public function test_a_half_day_counts_as_half(): void
    {
        $this->checkAndSave(['sami@example.test,,annual,2026-10-07,2026-10-07,am,'])->assertSessionHas('hr_status');

        $request = LeaveRequest::query()->sole();
        $this->assertTrue($request->half_day);
        $this->assertSame(0.5, $request->days);
        $this->assertSame('Morning half day', $request->reason);
        $this->assertSame(0.5, $this->annualTaken($this->person));
    }

    public function test_a_file_that_overlaps_an_earlier_import_is_refused(): void
    {
        $this->checkAndSave(['sami@example.test,,annual,2026-10-05,2026-10-06,,'])->assertSessionHas('hr_status');

        $problems = $this->problems($this->check(['sami@example.test,,annual,2026-10-06,2026-10-07,,']));

        $this->assertStringContainsString('Overlaps leave already on file', $problems[2]);
        $this->assertSame(1, LeaveRequest::query()->count());
    }

    public function test_hr_cannot_import_their_own_leave_but_another_holder_can(): void
    {
        $this->assertStringContainsString('Ask another HR holder', $this->problems($this->check(['hana@example.test,,annual,2026-10-05,2026-10-05,,']))[2]);

        $this->checkAndSave(['hana@example.test,,annual,2026-10-05,2026-10-05,,'], $this->otherHr)->assertSessionHas('hr_status');
        $this->assertSame(1.0, $this->annualTaken($this->hr));
    }

    public function test_an_import_is_undone_as_a_whole(): void
    {
        $this->checkAndSave([
            'sami@example.test,,annual,2026-10-05,2026-10-09,,',
            'omar@example.test,,annual,2026-10-05,2026-10-06,,',
        ]);
        $import = HrLeaveImport::query()->sole();

        $this->actingAsStaff($this->otherHr)->delete(route('hr.leave-import.undo', $import))
            ->assertRedirect(route('hr.leave-import.index'))
            ->assertSessionHas('hr_status', 'The import is undone: 2 leave requests cancelled. Nobody was notified.');

        $this->assertSame(2, LeaveRequest::query()->where('status', LeaveStatus::Cancelled->value)->count());
        $this->assertSame(0.0, $this->annualTaken($this->person));
        $this->assertSame($this->otherHr->id, $import->fresh()->undone_by);
        $this->assertSame(1, AuditLog::query()->where('action', 'hr_leave_import_undone')->count());

        $this->actingAsStaff($this->hr)->delete(route('hr.leave-import.undo', $import))->assertSessionHas('hr_error', 'This import was already undone.');
        $this->actingAsStaff($this->hr)->get(route('hr.leave-import.index'))->assertOk()->assertSee('Undone');
    }

    public function test_unpaid_leave_in_a_month_whose_payroll_is_sent_is_warned_about_but_allowed(): void
    {
        HrPayrollRun::factory()->create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 10, 'status' => HrPayrollRun::SENT]);

        $response = $this->check([
            'sami@example.test,,unpaid,2026-10-29,2026-11-03,,',
            'omar@example.test,,annual,2026-10-05,2026-10-05,,',
        ])->assertSee('Payroll for October 2026 is already sent');

        $checked = $response->viewData('checked');
        $this->assertCount(1, $checked['rows'][0]['warnings']);
        $this->assertSame([], $checked['rows'][1]['warnings']);
        $this->assertSame(0, $checked['with_errors']);
        $this->assertNotNull($response->viewData('token'));
    }

    public function test_saving_the_same_rows_twice_fails_on_the_overlap_and_saves_once(): void
    {
        $rows = app(PastLeave::class)->read(implode(',', PastLeave::COLUMNS)."\r\nsami@example.test,,annual,2026-10-05,2026-10-06,,\r\n");

        app(PastLeave::class)->save($rows, $this->hr);

        try {
            app(PastLeave::class)->save($rows, $this->hr);
            $this->fail('The second save should be refused.');
        } catch (LeaveDenied $denied) {
            $this->assertStringContainsString('Overlaps leave already on file', $denied->getMessage());
        }

        $this->assertSame(1, HrLeaveImport::query()->count());
        $this->assertSame(1, LeaveRequest::query()->count());
    }

    public function test_leave_in_a_year_already_carried_forward_is_refused_and_its_import_cannot_be_undone(): void
    {
        EmployeeProfile::query()->update(['joined_on' => '2024-01-01']);

        $this->checkAndSave(['sami@example.test,,annual,2025-10-06,2025-10-07,,'])->assertSessionHas('hr_status');
        $import = HrLeaveImport::query()->sole();

        LeaveAdjustment::factory()->create(['user_id' => $this->person->id, 'year' => 2026, 'kind' => LeaveAdjustment::KIND_CARRY]);

        $problems = $this->problems($this->check([
            'sami@example.test,,sick,2025-11-03,2025-11-03,,',
            'omar@example.test,,annual,2025-11-03,2025-11-03,,',
            'sami@example.test,,annual,2026-11-03,2026-11-03,,',
        ]));

        $this->assertStringContainsString('Leave in 2025 after its carry forward was made: undo the 2026 carry forward first, or record this as a balance adjustment', $problems[2]);
        $this->assertSame('', $problems[3]);
        $this->assertSame('', $problems[4]);

        $this->actingAsStaff($this->otherHr)->delete(route('hr.leave-import.undo', $import))
            ->assertSessionHas('hr_error', fn (string $error): bool => str_contains($error, 'Sami Staff') && str_contains($error, 'undo the 2026 carry forward first'));
        $this->assertNull($import->fresh()->undone_at);
        $this->assertSame(1, LeaveRequest::query()->where('status', LeaveStatus::Approved->value)->count());
    }

    public function test_slash_dates_are_read_month_first_when_a_date_can_only_be_month_first(): void
    {
        $response = $this->check(['sami@example.test,,annual,10/05/2026,10/23/2026,,'])->assertSee('were read as month/day');
        $row = $response->viewData('checked')['rows'][0];

        $this->assertSame('2026-10-05', $row['from']);
        $this->assertSame('2026-10-23', $row['to']);
        $this->assertSame([], $row['problems']);
    }

    public function test_slash_dates_are_read_day_first_with_a_warning_when_nothing_settles_it(): void
    {
        $response = $this->check(['sami@example.test,,annual,05/10/2026,06/10/2026,,'])->assertSee('Dates like 03/04/2026 were read as day/month');
        $row = $response->viewData('checked')['rows'][0];

        $this->assertSame('2026-10-05', $row['from']);
        $this->assertSame('2026-10-06', $row['to']);

        $settled = $this->check(['sami@example.test,,annual,05/10/2026,23/10/2026,,'])->assertDontSee('Dates like 03/04/2026');
        $this->assertSame('2026-10-05', $settled->viewData('checked')['rows'][0]['from']);
    }

    public function test_a_file_mixing_day_first_and_month_first_dates_is_refused(): void
    {
        $this->check([
            'sami@example.test,,annual,23/10/2026,23/10/2026,,',
            'omar@example.test,,annual,10/23/2026,10/23/2026,,',
        ])->assertRedirect(route('hr.leave-import.index'))->assertSessionHas('hr_error', fn (string $error): bool => str_contains($error, 'mixes day/month dates'));
    }

    public function test_a_row_longer_than_a_year_is_refused(): void
    {
        EmployeeProfile::query()->update(['joined_on' => '2024-01-01']);

        $problems = $this->problems($this->check([
            'sami@example.test,,unpaid,2025-01-01,2026-12-01,,',
            'omar@example.test,,unpaid,2025-12-01,2026-11-30,,',
        ]));

        $this->assertStringContainsString('more than 366 days', $problems[2]);
        $this->assertStringNotContainsString('more than 366 days', $problems[3]);
    }

    public function test_hr_cannot_undo_an_import_holding_their_own_leave(): void
    {
        $this->checkAndSave(['hana@example.test,,annual,2026-10-05,2026-10-05,,'], $this->otherHr)->assertSessionHas('hr_status');
        $import = HrLeaveImport::query()->sole();

        $this->actingAsStaff($this->hr)->delete(route('hr.leave-import.undo', $import))
            ->assertSessionHas('hr_error', fn (string $error): bool => str_contains($error, 'Ask another HR holder'));
        $this->assertNull($import->fresh()->undone_at);

        $this->actingAsStaff($this->otherHr)->delete(route('hr.leave-import.undo', $import))->assertSessionHas('hr_status');
        $this->assertNotNull($import->fresh()->undone_at);
    }

    public function test_undo_cancels_each_request_with_its_own_audit_without_notices_and_warns_about_sent_payroll(): void
    {
        Notification::fake();
        $this->checkAndSave([
            'sami@example.test,,unpaid,2026-10-05,2026-10-06,,',
            'omar@example.test,,annual,2026-10-05,2026-10-06,,',
        ])->assertSessionHas('hr_status');
        $import = HrLeaveImport::query()->sole();
        HrPayrollRun::factory()->create(['company_id' => $this->company->id, 'year' => 2026, 'month' => 10, 'status' => HrPayrollRun::SENT]);

        $this->actingAsStaff($this->otherHr)->delete(route('hr.leave-import.undo', $import))
            ->assertSessionHas('hr_status')
            ->assertSessionHas('hr_payroll_warnings', fn (array $warnings): bool => count($warnings) === 1 && str_contains($warnings[0], 'Payroll for October 2026 is already sent') && str_contains($warnings[0], 'Sami Staff'));

        $this->assertSame(2, AuditLog::query()->where('action', 'leave_cancelled')->where('user_id', $this->otherHr->id)->count());
        $this->assertSame(2, LeaveRequest::query()->where('status', LeaveStatus::Cancelled->value)->count());
        Notification::assertNothingSent();
    }

    public function test_a_file_without_the_person_columns_is_refused(): void
    {
        $file = UploadedFile::fake()->createWithContent('past-leave.csv', "leave_type,from,to\r\nannual,2026-10-05,2026-10-05\r\n");

        $this->actingAsStaff($this->hr)->post(route('hr.leave-import.check'), ['file' => $file])
            ->assertRedirect(route('hr.leave-import.index'))
            ->assertSessionHas('hr_error');
    }
}
