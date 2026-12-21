<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Reports\BulkUpload;
use App\Models\AuditLog;
use App\Models\EmployeeProfile;
use App\Models\HrCompany;
use App\Models\HrCostCentre;
use App\Models\HrGrade;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Filling employee files from a CSV file: joiners, changes and leavers, checked first and then applied. */
class BulkUploadTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $manager;

    private User $person;

    private User $other;

    private HrCompany $company;

    protected function setUp(): void
    {
        parent::setUp();

        // Wednesday 14 April 2027 in Dubai.
        $this->travelTo(CarbonImmutable::parse('2027-04-14 06:00:00', 'UTC'));

        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR', 'email' => 'hana@example.test']);
        $this->manager = User::factory()->role(Role::Employee)->create(['name' => 'Mona Manager', 'email' => 'mona@example.test']);
        $this->person = User::factory()->role(Role::Employee)->create(['name' => 'Sami Staff', 'email' => 'sami@example.test']);
        $this->other = User::factory()->role(Role::Employee)->create(['name' => 'Omar Other', 'email' => 'omar@example.test']);

        $this->company = HrCompany::factory()->create(['name' => 'Westwind Gulf', 'employee_no_prefix' => 'AE']);
        HrCompany::factory()->draft()->create(['name' => 'Westwind India']);
        HrGrade::factory()->create(['code' => 'C', 'name' => 'Grade C']);
        HrCostCentre::factory()->create(['code' => 'OPS', 'company_id' => $this->company->id]);
    }

    /**
     * @param  list<string>  $lines
     */
    private function check(string $kind, array $lines, ?User $as = null): TestResponse
    {
        $file = UploadedFile::fake()->createWithContent($kind.'.csv', implode("\r\n", [implode(',', BulkUpload::COLUMNS[$kind]), ...$lines])."\r\n");

        return $this->actingAsStaff($as ?? $this->hr)->post(route('hr.reports.upload.check'), ['kind' => $kind, 'file' => $file]);
    }

    /**
     * @param  list<string>  $lines
     */
    private function checkAndApply(string $kind, array $lines): TestResponse
    {
        $token = $this->check($kind, $lines)->assertOk()->viewData('token');
        $this->assertNotNull($token);

        return $this->actingAsStaff($this->hr)->post(route('hr.reports.upload.apply'), ['token' => $token]);
    }

    public function test_the_upload_page_and_its_templates_are_for_hr_only(): void
    {
        $this->actingAsStaff($this->person)->get(route('hr.reports.upload'))->assertForbidden();
        $this->actingAsStaff($this->person)->get(route('hr.reports.upload.template', 'joiners'))->assertForbidden();
        $this->check('joiners', ['sami@example.test,,2027-04-01,,,,,,,,,,,'], $this->person)->assertForbidden();
        $this->actingAsStaff($this->person)->post(route('hr.reports.upload.apply'), ['token' => str_repeat('a', 40)])->assertForbidden();

        $this->actingAsStaff($this->hr)->get(route('hr.reports.upload'))->assertOk()
            ->assertSee('Upload employee files')->assertSee('Check the file')->assertSee('An upload never creates an account');

        foreach (BulkUpload::COLUMNS as $kind => $columns) {
            $this->assertStringNotContainsString('.', (string) parse_url(route('hr.reports.upload.template', $kind), PHP_URL_PATH));
            $template = $this->actingAsStaff($this->hr)->get(route('hr.reports.upload.template', $kind))->assertOk()->streamedContent();
            $this->assertSame("\u{FEFF}".implode(',', $columns)."\r\n", $template);
        }

        $this->actingAsStaff($this->hr)->get('/hr/reports/upload/template/payroll')->assertNotFound();
    }

    public function test_dates_are_read_as_year_first_or_day_first(): void
    {
        $this->assertSame('2027-04-01', BulkUpload::date('2027-04-01'));
        $this->assertSame('2027-04-01', BulkUpload::date('01/04/2027'));
        $this->assertSame('2027-04-01', BulkUpload::date('1/4/2027'));
        $this->assertNull(BulkUpload::date('31/02/2027'));
        $this->assertNull(BulkUpload::date('04-01-2027'));
        $this->assertNull(BulkUpload::date('1 April 2027'));
    }

    public function test_checking_a_file_reports_bad_rows_and_saves_nothing(): void
    {
        $response = $this->check('joiners', [
            'sami@example.test,,01/04/2027,2027-07-01,Westwind Gulf,c,ops,Sales executive,Employee,mona@example.test,03/02/1990,Jordanian,male,single',
            'nobody@example.test,,2027-04-01,,,,,,,,,,,',
            'omar@example.test,,April 2027,,Westwind Mars,Z,NOPE,,robot,omar@example.test,,,,',
            'mona@example.test,,,,Westwind India,,,,,,,,,',
            'SAMI@example.test,,2027-04-01,,,,,,,,,,,',
            ',,,,,,,,,,,,,',
        ])->assertOk()
            ->assertSee('5 rows read')
            ->assertSee('1 person would change')
            ->assertSee('4 rows with a problem')
            ->assertSee('Nothing has been saved yet.')
            ->assertSee('No HRMS account with this email')
            ->assertSee('Give the date as YYYY-MM-DD or DD/MM/YYYY.')
            ->assertSee('No company or branch with this name.')
            ->assertSee('No grade with this code.')
            ->assertSee('A person cannot be their own manager.')
            ->assertSee('This company is a draft or not active. Confirm it on Organisation first.')
            ->assertSee('This email is also on row 2. Keep one row for each person.')
            ->assertSee('Apply to 1 person');

        $errors = collect($response->viewData('checked')['errors']);
        $this->assertSame([3], $errors->where('problem', 'No HRMS account with this email')->pluck('row')->all());
        $this->assertEqualsCanonicalizing(['joined_on', 'company', 'grade', 'cost_centre', 'employment_type', 'manager_email'], $errors->where('row', 4)->pluck('column')->all());
        $this->assertEqualsCanonicalizing(['joined_on', 'company'], $errors->where('row', 5)->pluck('column')->all());
        $this->assertSame(['email'], $errors->where('row', 6)->pluck('column')->all());
        $this->assertSame(['joined_on', 'probation_ends_on', 'date_of_birth', 'nationality', 'gender', 'marital_status', 'designation', 'company', 'grade', 'cost_centre', 'manager_email'], $response->viewData('checked')['changes'][0]['columns']);

        $this->assertSame(0, EmployeeProfile::query()->count());
        $this->assertNull($this->person->fresh()->reports_to_id);
        $this->assertSame(0, AuditLog::query()->whereIn('action', ['employee_file_saved', 'hr_bulk_upload_applied'])->count());
        $this->assertSame(0, User::query()->where('email', 'nobody@example.test')->count());
    }

    public function test_hr_cannot_change_their_own_file_by_upload(): void
    {
        $this->check('changes', ['hana@example.test,,,,,c,,,,,,,,'])->assertOk()
            ->assertSee('You cannot change your own staff file by upload. Ask for the change on My file: your manager approves it.')
            ->assertSee('1 row with a problem');
        $this->assertNull($this->hr->employeeProfile()->first()?->grade_id);
    }

    public function test_a_file_that_cannot_be_read_is_refused(): void
    {
        $post = fn (UploadedFile $file, string $kind = 'joiners') => $this->actingAsStaff($this->hr)->post(route('hr.reports.upload.check'), ['kind' => $kind, 'file' => $file]);

        $post(UploadedFile::fake()->create('joiners.xlsx', 10))->assertSessionHasErrors('file');
        $post(UploadedFile::fake()->createWithContent('joiners.csv', "email,joined_on\r\n"), 'payroll')->assertSessionHasErrors('kind');
        $post(UploadedFile::fake()->createWithContent('joiners.csv', "email,joined_on,salary\r\nsami@example.test,2027-04-01,9000\r\n"))
            ->assertRedirect(route('hr.reports.upload'))->assertSessionHas('hr_error', 'The file has a column this upload does not use: salary. Use the new joiners template without renaming its columns.');
        $post(UploadedFile::fake()->createWithContent('joiners.csv', "email,designation\r\nsami@example.test,Clerk\r\n"))
            ->assertSessionHas('hr_error', 'The file has no column called joined_on. Use the new joiners template without renaming its columns.');
        $post(UploadedFile::fake()->createWithContent('joiners.csv', "email,joined_on\r\n"))->assertSessionHas('hr_error', 'The file has column names but no rows under them.');

        $tooMany = "email,joined_on\r\n".str_repeat("sami@example.test,2027-04-01\r\n", BulkUpload::MAX_ROWS + 1);
        $post(UploadedFile::fake()->createWithContent('joiners.csv', $tooMany))->assertSessionHas('hr_error', 'The file has more than 2,000 rows. Split it into smaller files.');

        // Excel in some countries separates with semicolons and writes headings its own way.
        $this->actingAsStaff($this->hr)->post(route('hr.reports.upload.check'), ['kind' => 'joiners', 'file' => UploadedFile::fake()->createWithContent('joiners.csv', "\u{FEFF}Email;Joined On\r\nsami@example.test;01/04/2027\r\n")])
            ->assertOk()->assertSee('1 person would change');
        $this->assertSame(0, EmployeeProfile::query()->count());
    }

    public function test_applying_saves_only_the_rows_without_problems_and_audits_each_person(): void
    {
        $this->checkAndApply('joiners', [
            'sami@example.test,,01/04/2027,2027-07-01,Westwind Gulf,c,ops,Sales executive,Employee,mona@example.test,03/02/1990,Jordanian,male,single',
            'nobody@example.test,,2027-04-01,,,,,,,,,,,',
            'omar@example.test,,not a date,,,,,,,,,,,',
            'mona@example.test,M-77,2027-04-05,,,,,,consultant,,,,,',
        ])->assertRedirect(route('hr.reports.upload'))
            ->assertSessionHas('hr_status', 'New joiners: 2 people saved. 2 left out because of the problems listed below.');

        $sami = EmployeeProfile::query()->where('user_id', $this->person->id)->sole();
        $this->assertSame(['2027-04-01', '2027-07-01', '1990-02-03'], [$sami->joined_on->toDateString(), $sami->probation_ends_on->toDateString(), $sami->date_of_birth->toDateString()]);
        $this->assertSame([$this->company->id, 'AE0001', 'Sales executive', 'employee', 'Jordanian', 'male', 'single'], [$sami->company_id, $sami->employee_no, $sami->designation, $sami->employment_type, $sami->nationality, $sami->gender, $sami->marital_status]);
        $this->assertSame([HrGrade::query()->sole()->id, HrCostCentre::query()->sole()->id], [$sami->grade_id, $sami->cost_centre_id]);
        $this->assertSame($this->manager->id, (int) $this->person->fresh()->reports_to_id);

        $mona = EmployeeProfile::query()->where('user_id', $this->manager->id)->sole();
        $this->assertSame(['M-77', '2027-04-05', 'consultant', null], [$mona->employee_no, $mona->joined_on->toDateString(), $mona->employment_type, $mona->company_id]);

        // The rows with a problem saved nothing, and no account was created.
        $this->assertSame(2, EmployeeProfile::query()->count());
        $this->assertSame(4, User::query()->count());

        $this->assertEqualsCanonicalizing([(string) $this->person->id, (string) $this->manager->id], AuditLog::query()->where('action', 'employee_file_saved')->pluck('entity_id')->all());
        $this->assertSame([(string) $this->person->id], AuditLog::query()->where('action', 'employee_personal_saved')->pluck('entity_id')->all());
        $this->assertSame(2, AuditLog::query()->where('action', 'employee_organisation_saved')->count());
        $this->assertSame(['reports_to_id' => $this->manager->id], AuditLog::query()->where('action', 'hr_reports_to_changed')->sole()->after);
        $summary = AuditLog::query()->where('action', 'hr_bulk_upload_applied')->sole();
        $this->assertSame($this->hr->id, $summary->user_id);
        $this->assertSame(['joiners', 4, 2, 2], [$summary->context['kind'], $summary->context['rows'], $summary->context['saved'], $summary->context['with_errors']]);

        // The problems are listed again after applying.
        $this->actingAsStaff($this->hr)->withSession(['hr_upload_applied' => ['errors' => [['row' => 3, 'column' => 'email', 'problem' => 'No HRMS account with this email']]]])
            ->get(route('hr.reports.upload'))->assertOk()->assertSee('Problems in the file (1)')->assertSee('No HRMS account with this email');
    }

    public function test_a_checked_file_is_applied_once_and_only_by_the_person_who_checked_it(): void
    {
        $token = $this->check('joiners', ['sami@example.test,,2027-04-01,,,,,,,,,,,'])->viewData('token');
        $secondHr = User::factory()->role(Role::HumanResources)->create();

        $this->actingAsStaff($secondHr)->post(route('hr.reports.upload.apply'), ['token' => $token])->assertSessionHas('hr_error');
        $this->assertSame(0, EmployeeProfile::query()->count());

        $this->actingAsStaff($this->hr)->post(route('hr.reports.upload.apply'), ['token' => $token])->assertSessionHas('hr_status', 'New joiners: 1 person saved.');
        $this->actingAsStaff($this->hr)->post(route('hr.reports.upload.apply'), ['token' => $token])
            ->assertSessionHas('hr_error', 'The checked file is no longer held: it is kept for 20 minutes and applied once. Upload it again.');
        $this->actingAsStaff($this->hr)->post(route('hr.reports.upload.apply'), ['token' => 'short'])->assertSessionHasErrors('token');
        $this->assertSame(1, AuditLog::query()->where('action', 'hr_bulk_upload_applied')->count());

        // A file with nothing to save gives no token to apply.
        $this->check('joiners', ['sami@example.test,,2027-04-01,,,,,,,,,,,'])->assertOk()
            ->assertSee('0 people would change')->assertSee('1 already up to date')->assertSee('There is nothing to apply.')->assertViewHas('token', null);
    }

    public function test_changes_touch_only_the_cells_that_are_filled_in(): void
    {
        EmployeeProfile::factory()->create(['user_id' => $this->person->id, 'employee_no' => 'AE0009', 'joined_on' => '2026-01-05', 'designation' => 'Clerk', 'nationality' => 'Jordanian', 'company_id' => $this->company->id]);
        EmployeeProfile::factory()->create(['user_id' => $this->other->id, 'employee_no' => 'AE0010', 'designation' => 'Driver']);

        $this->check('changes', [
            'sami@example.test,AE0010,,,,,,,,,,,,',
            'omar@example.test,,,,,,,,,,,,,',
            'mona@example.test,,,,,,,,,sami@example.test,,,,',
        ])->assertOk()
            ->assertSee('Someone else already has this employee number.')
            ->assertSee('Every other cell in this row is empty, so there is nothing to change.')
            ->assertSee('1 person would change');

        // Sami reports to Mona after this; Mona cannot then report to Sami.
        $this->person->forceFill(['reports_to_id' => $this->manager->id])->save();
        $this->check('changes', ['mona@example.test,,,,,,,,,sami@example.test,,,,'])->assertOk()->assertSee('Sami Staff already reports to Mona Manager.', false);

        $this->checkAndApply('changes', [
            'sami@example.test,,,,,C,,Senior clerk,,,,,,',
            'omar@example.test,AE0010,,,,,,Driver,,,,,,',
        ])->assertSessionHas('hr_status', 'Changes: 1 person saved. 1 already up to date.');

        $sami = EmployeeProfile::query()->where('user_id', $this->person->id)->sole();
        $this->assertSame(['Senior clerk', 'AE0009', '2026-01-05', 'Jordanian', $this->company->id], [$sami->designation, $sami->employee_no, $sami->joined_on->toDateString(), $sami->nationality, $sami->company_id]);
        $this->assertSame(HrGrade::query()->sole()->id, $sami->grade_id);
        $this->assertSame(0, AuditLog::query()->where('entity_id', (string) $this->other->id)->count());
    }

    public function test_leavers_get_their_last_working_day_and_exit_details(): void
    {
        EmployeeProfile::factory()->create(['user_id' => $this->person->id, 'joined_on' => '2026-01-05']);
        EmployeeProfile::factory()->create(['user_id' => $this->other->id, 'joined_on' => '2027-02-01']);

        $this->check('leavers', [
            'sami@example.test,,resignation,,',
            'omar@example.test,2027-01-15,sacked,,maybe',
        ])->assertOk()
            ->assertSee('This cannot be empty.')
            ->assertSee('The last working day cannot be before the joining date (2027-02-01).')
            ->assertSee('Use one of: Resignation, Termination, End of contract, Other.')
            ->assertSee('Write yes or no.')
            ->assertSee('0 people would change');

        $this->checkAndApply('leavers', [
            'sami@example.test,30/04/2027,End of contract,Contract ran out,No',
            'omar@example.test,2027-05-31,resignation,,yes',
        ])->assertSessionHas('hr_status', 'Leavers: 2 people saved.');

        $sami = EmployeeProfile::query()->where('user_id', $this->person->id)->sole();
        $this->assertSame(['2027-04-30', 'end_of_contract', 'Contract ran out', false], [$sami->left_on->toDateString(), $sami->exit_type, $sami->exit_reason, $sami->rehire_eligible]);
        $omar = EmployeeProfile::query()->where('user_id', $this->other->id)->sole();
        $this->assertSame(['2027-05-31', 'resignation', null, true], [$omar->left_on->toDateString(), $omar->exit_type, $omar->exit_reason, $omar->rehire_eligible]);
        $this->assertTrue($this->person->fresh()->is_active);
        $this->assertSame(2, AuditLog::query()->where('action', 'employee_file_saved')->count());
    }
}
