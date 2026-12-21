<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Attendance\AttendanceFileImport;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrAttendanceDay;
use App\Models\HrAttendanceImport;
use App\Models\HrCompany;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Attendance files from other time clocks: HR says which columns hold what, sees the days and the rows that cannot be
 * read before saving, the columns are kept for the company, and saving the same file twice changes nothing.
 */
class AttendanceFileImportTest extends TestCase
{
    use LazilyRefreshDatabase;

    private HrCompany $gulf;

    private HrCompany $oman;

    private User $gulfHr;

    private User $omanHr;

    private User $person;

    private User $inOman;

    private string $lastRedirect = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-16 06:00:00', 'UTC'));
        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE']);
        $this->oman = HrCompany::factory()->create(['name' => 'SAMPLE Oman', 'country' => 'OM']);
        $this->gulfHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Aisha Gulf']);
        HrAccessGrant::factory()->holder($this->gulfHr)->country('AE')->create();
        $this->omanHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Olga Oman']);
        HrAccessGrant::factory()->holder($this->omanHr)->country('OM')->create();
        $this->person = User::factory()->role(Role::Employee)->create(['name' => 'Pat Person', 'email' => 'pat@example.test']);
        EmployeeProfile::factory()->create(['user_id' => $this->person->id, 'company_id' => $this->gulf->id, 'employee_no' => 'WG-001', 'joined_on' => '2025-01-01']);
        $this->inOman = User::factory()->role(Role::Employee)->create(['name' => 'Omar Oman']);
        EmployeeProfile::factory()->create(['user_id' => $this->inOman->id, 'company_id' => $this->oman->id, 'employee_no' => 'WO-001', 'joined_on' => '2025-01-01']);
    }

    public function test_a_file_with_in_and_out_columns_is_previewed_then_saved_once(): void
    {
        $csv = implode("\n", [
            'Badge,Day,Clock in,Clock out',
            'WG-001,14/12/2026,08:55,18:20',
            'WG-001,15/12/2026,09:30,',
            'WO-001,14/12/2026,08:00,17:00',
            'WG-001,31/02/2026,08:00,17:00',
            'NOBODY,14/12/2026,08:00,17:00',
        ]);
        $mapping = ['person_column' => 'Badge', 'person_key' => 'employee_no', 'date_column' => 'Day', 'date_format' => 'd/m/Y', 'mode' => 'in_out', 'in_column' => 'Clock in', 'out_column' => 'Clock out'];

        $this->upload($this->gulfHr, $csv, $mapping)->assertRedirect();
        $page = $this->followPreview();
        $page->assertOk()->assertSee('5 rows read · 2 days to save · 3 rows that cannot be read.')
            ->assertSee('Line 4: &quot;WO-001&quot; is not someone of SAMPLE Gulf you look after.', false)
            ->assertSee('Line 5: Pat Person: the date is not a date like DD/MM/YYYY.');
        $this->assertSame(0, HrAttendanceDay::query()->count(), 'Nothing is saved before HR confirms.');
        $this->assertSame('Badge', app(AttendanceFileImport::class)->mappingFor($this->gulf->id)['person_column']);

        $token = $this->tokenOf($page);
        $this->actingAsStaff($this->gulfHr)->post(route('hr.attendance.file-import.store'), ['token' => $token])->assertSessionHas('hr_status');
        $days = HrAttendanceDay::query()->where('user_id', $this->person->id)->orderBy('work_date')->get();
        $this->assertSame([['08:55:00', '18:20:00', 'import'], ['09:30:00', null, 'import']], $days->map(fn (HrAttendanceDay $day): array => [$day->first_in, $day->last_out, $day->sources])->all());
        $this->assertSame(1, HrAttendanceImport::query()->where('source', HrAttendanceImport::FILE)->count());
        $this->assertFalse(HrAttendanceDay::query()->where('user_id', $this->inOman->id)->exists());

        // The token is used once; the same file again changes nothing.
        $this->actingAsStaff($this->gulfHr)->post(route('hr.attendance.file-import.store'), ['token' => $token])->assertSessionHas('hr_error');
        $this->upload($this->gulfHr, $csv, $mapping);
        $this->actingAsStaff($this->gulfHr)->post(route('hr.attendance.file-import.store'), ['token' => $this->tokenOf($this->followPreview())]);
        $latest = HrAttendanceImport::query()->latest('id')->firstOrFail();
        $this->assertSame([0, 0, 2], [$latest->rows_created, $latest->rows_updated, $latest->rows_unchanged]);
        $this->assertSame(2, HrAttendanceDay::query()->count());
    }

    public function test_a_file_with_one_time_column_and_a_direction_reads_the_first_in_and_last_out(): void
    {
        $csv = implode("\n", [
            'Email,Stamp,Dir',
            'pat@example.test,2026-12-14 08:50,IN',
            'pat@example.test,2026-12-14 13:00,OUT',
            'pat@example.test,2026-12-14 14:00,IN',
            'pat@example.test,2026-12-14 18:05,OUT',
            'pat@example.test,2026-12-14 18:10,SIDEWAYS',
        ]);
        $mapping = ['person_column' => 'Email', 'person_key' => 'email', 'mode' => 'stamp', 'time_column' => 'Stamp', 'direction_column' => 'Dir', 'in_word' => 'in', 'out_word' => 'out'];

        $preview = app(AttendanceFileImport::class)->preview($this->gulf, $csv, $mapping, $this->gulfHr);

        $this->assertSame([['user_id' => $this->person->id, 'name' => 'Pat Person', 'date' => '2026-12-14', 'in' => '08:50:00', 'out' => '18:05:00']], $preview['days']);
        $this->assertCount(1, $preview['errors']);
        $this->assertSame(6, $preview['errors'][0]['line']);
    }

    public function test_only_hr_of_the_company_imports_for_it(): void
    {
        $csv = "Employee No,Date,In,Out\nWG-001,2026-12-14,08:55,18:00";

        $this->upload($this->omanHr, $csv, [])->assertForbidden();
        $this->actingAsStaff($this->omanHr)->get(route('hr.attendance.file-import', ['company' => $this->gulf->id]))->assertForbidden();
        $this->actingAsStaff($this->person)->get(route('hr.attendance.file-import'))->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->get(route('hr.attendance.file-import'))->assertOk()->assertSee('Import an attendance file');
    }

    /** @param  array<string, string>  $mapping */
    private function upload(User $actor, string $csv, array $mapping): TestResponse
    {
        $response = $this->actingAsStaff($actor)->post(route('hr.attendance.file-import.preview'), [
            'company_id' => $this->gulf->id,
            'file' => UploadedFile::fake()->createWithContent('clock.csv', $csv),
            'mapping' => $mapping + AttendanceFileImport::DEFAULT_MAPPING,
        ]);
        $this->lastRedirect = (string) $response->headers->get('Location');

        return $response;
    }

    private function followPreview(): TestResponse
    {
        return $this->actingAsStaff($this->gulfHr)->get($this->lastRedirect);
    }

    private function tokenOf(TestResponse $page): string
    {
        preg_match('/name="token" value="([A-Za-z0-9]{32})"/', (string) $page->getContent(), $match);

        return $match[1] ?? '';
    }
}
