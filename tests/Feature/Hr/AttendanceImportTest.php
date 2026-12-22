<?php

namespace Tests\Feature\Hr;

use App\Auth\MachineTokens;
use App\Auth\Role;
use App\Hr\Attendance\BiostarDailyReport;
use App\Hr\OwnRecord;
use App\Models\AuditLog;
use App\Models\EmployeeProfile;
use App\Models\HrAttendanceDay;
use App\Models\HrAttendanceImport;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Reading the door scanner's Daily report: the real sample and its variants, re-imports, linking and the bot. */
class AttendanceImportTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** A real BioStar 2 Daily export, names replaced: 22 rows, 10 absent, 10 without a punch-out, 2 with both punches. */
    public const SAMPLE = <<<'CSV'
Date,Name,User ID,Department,Shift,Leave,In,Out,Exception,Regular hours,Overtime hours,Total Work Hours
2026/12/15,Sample Person,396,All Users/HEAD OFFICE,Regular Shift,-,10:38:13,-,"Insufficient work time, Missing Punch Out",0:00:00,0:00:00,0:00:00
2026/12/15,Sample Person,407,All Users/HEAD OFFICE,Regular Shift,-,08:03:48,-,"Insufficient work time, Missing Punch Out",0:00:00,0:00:00,0:00:00
2026/12/15,Sample Person,507,All Users/HEAD OFFICE,Regular Shift,-,09:07:32,-,"Insufficient work time, Missing Punch Out",0:00:00,0:00:00,0:00:00
2026/12/15,Sample Person,675,All Users/HEAD OFFICE,Regular Shift,-,08:07:10,-,"Insufficient work time, Missing Punch Out",0:00:00,0:00:00,0:00:00
2026/12/15,Sample Person,37,All Users/HEAD OFFICE,Regular Shift,-,07:25:08,-,"Insufficient work time, Missing Punch Out",0:00:00,0:00:00,0:00:00
2026/12/15,Sample Person,109,All Users/HEAD OFFICE,Regular Shift,-,10:37:24,-,"Insufficient work time, Missing Punch Out",0:00:00,0:00:00,0:00:00
2026/12/15,Sample Person,382,All Users/HEAD OFFICE,Regular Shift,-,-,-,Absence,0:00:00,0:00:00,0:00:00
2026/12/15,Sample Person,602,All Users/HEAD OFFICE,Regular Shift,-,08:41:19,11:08:50,Insufficient work time,2:27:31,0:00:00,2:27:31
2026/12/15,Sample Person,220,All Users/HEAD OFFICE,Regular Shift,-,-,-,Absence,0:00:00,0:00:00,0:00:00
2026/12/15,Sample Person,380,All Users/HEAD OFFICE,Regular Shift,-,07:55:36,-,"Insufficient work time, Missing Punch Out",0:00:00,0:00:00,0:00:00
2026/12/15,Sample Person,57,All Users/HEAD OFFICE,Regular Shift,-,-,-,Absence,0:00:00,0:00:00,0:00:00
2026/12/15,Sample Person,392,All Users/HEAD OFFICE,Regular Shift,-,-,-,Absence,0:00:00,0:00:00,0:00:00
2026/12/15,Sample Person,539,All Users/HEAD OFFICE,Regular Shift,-,-,-,Absence,0:00:00,0:00:00,0:00:00
2026/12/15,Sample Person,342,All Users/HEAD OFFICE,Regular Shift,-,08:34:27,-,"Insufficient work time, Missing Punch Out",0:00:00,0:00:00,0:00:00
2026/12/15,Sample Person,78,All Users/HEAD OFFICE,Regular Shift,-,08:17:38,10:35:48,Insufficient work time,2:18:10,0:00:00,2:18:10
2026/12/15,Sample Person,381,All Users/HEAD OFFICE,Regular Shift,-,-,-,Absence,0:00:00,0:00:00,0:00:00
2026/12/15,Sample Person,61,All Users/HEAD OFFICE,Regular Shift,-,08:06:08,-,"Insufficient work time, Missing Punch Out",0:00:00,0:00:00,0:00:00
2026/12/15,Sample Person,35,All Users/HEAD OFFICE,Regular Shift,-,08:13:50,-,"Insufficient work time, Missing Punch Out",0:00:00,0:00:00,0:00:00
2026/12/15,Sample Person,31,All Users/HEAD OFFICE,Regular Shift,-,-,-,Absence,0:00:00,0:00:00,0:00:00
2026/12/15,Sample Person,513,All Users/HEAD OFFICE,Regular Shift,-,-,-,Absence,0:00:00,0:00:00,0:00:00
2026/12/15,Sample Person,218,All Users/HEAD OFFICE,Regular Shift,-,-,-,Absence,0:00:00,0:00:00,0:00:00
2026/12/15,Sample Person,545,All Users/HEAD OFFICE,Regular Shift,-,-,-,Absence,0:00:00,0:00:00,0:00:00
CSV;

    private User $hr;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-16 06:00:00', 'UTC'));
        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->staff = User::factory()->role(Role::Employee)->create(['name' => 'Sami Staff']);
    }

    public function test_the_real_sample_is_read_row_by_row(): void
    {
        $parsed = app(BiostarDailyReport::class)->parse(self::SAMPLE);

        $this->assertSame([], $parsed['errors']);
        $this->assertSame(22, $parsed['read']);
        $this->assertCount(22, $parsed['rows']);
        $rows = collect($parsed['rows']);
        $this->assertSame(10, $rows->where('scanner_exceptions', 'Absence')->count());
        $this->assertSame(10, $rows->where('scanner_exceptions', 'Insufficient work time, Missing Punch Out')->count());
        $this->assertSame(2, $rows->filter(fn (array $row): bool => $row['first_in'] !== null && $row['last_out'] !== null)->count());

        $complete = $parsed['rows']['602|2026-12-15'];
        $this->assertSame('08:41:19', $complete['first_in']);
        $this->assertSame('11:08:50', $complete['last_out']);
        $this->assertSame(147, $complete['regular_minutes']);
        $this->assertSame(147, $complete['total_minutes']);
        $this->assertSame(0, $complete['overtime_minutes']);
        $this->assertSame('Insufficient work time', $complete['scanner_exceptions']);
        $this->assertNull($complete['scanner_leave']);

        $noOut = $parsed['rows']['396|2026-12-15'];
        $this->assertSame('10:38:13', $noOut['first_in']);
        $this->assertNull($noOut['last_out']);

        $absent = $parsed['rows']['382|2026-12-15'];
        $this->assertNull($absent['first_in']);
        $this->assertNull($absent['last_out']);
    }

    public function test_a_byte_order_mark_windows_line_ends_semicolons_and_day_first_dates_read_the_same(): void
    {
        $lines = explode("\n", self::SAMPLE);
        $variant = "\xEF\xBB\xBF".implode("\r\n", array_map(function (string $line, int $index): string {
            $cells = str_getcsv($line, ',', '"', '');

            if ($index > 0) {
                $cells[0] = substr($cells[0], 8, 2).'/'.substr($cells[0], 5, 2).'/'.substr($cells[0], 0, 4);
            }

            return implode(';', array_map(fn (string $cell): string => str_contains($cell, ',') ? '"'.$cell.'"' : $cell, $cells));
        }, $lines, array_keys($lines)))."\r\n";

        $this->assertStringStartsWith("\xEF\xBB\xBFDate;Name;User ID", $variant);
        $this->assertStringContainsString("\r\n15/12/2026;Sample Person;396;", $variant);

        $reader = app(BiostarDailyReport::class);
        $plain = $reader->parse(self::SAMPLE);
        $read = $reader->parse($variant);

        $this->assertSame([], $read['errors']);
        $this->assertSame(22, $read['read']);
        $this->assertSame(array_keys($plain['rows']), array_keys($read['rows']));

        foreach ($plain['rows'] as $key => $row) {
            foreach (['scanner_user_id', 'work_date', 'first_in', 'last_out', 'regular_minutes', 'overtime_minutes', 'total_minutes', 'scanner_exceptions', 'scanner_leave'] as $field) {
                $this->assertSame($row[$field], $read['rows'][$key][$field], $key.' '.$field);
            }
        }
    }

    public function test_bad_lines_are_rejected_and_reported_and_the_rest_is_read(): void
    {
        $reader = app(BiostarDailyReport::class);

        $this->assertStringContainsString('Missing: User id', $reader->parse("Date,Name,In,Out\n2026/12/15,X,-,-")['errors'][0]['message']);
        $this->assertStringContainsString('not a text CSV', $reader->parse("PK\0\0binary")['errors'][0]['message']);

        $parsed = $reader->parse(implode("\n", [
            'Date,Name,User ID,Department,Shift,Leave,In,Out,Exception,Regular hours,Overtime hours,Total Work Hours',
            '2026/13/40,A,11,D,S,-,-,-,Absence,0:00:00,0:00:00,0:00:00',
            '2026/12/15,B,,D,S,-,-,-,Absence,0:00:00,0:00:00,0:00:00',
            '2026/12/15,C,12,D,S,-,25:00:00,-,Absence,0:00:00,0:00:00,0:00:00',
            '2026/12/15,D,13,D,S,Annual Leave,-,-,"Early leave, Night shift oddity",0:00:00,1:30:00,0:00:00',
        ]));

        $this->assertSame(4, $parsed['read']);
        $this->assertSame([2, 3, 4], array_column($parsed['errors'], 'line'));
        $this->assertCount(1, $parsed['rows']);
        $this->assertSame('Early leave, Night shift oddity', $parsed['rows']['13|2026-12-15']['scanner_exceptions']);
        $this->assertSame('Annual Leave', $parsed['rows']['13|2026-12-15']['scanner_leave']);
        $this->assertSame(90, $parsed['rows']['13|2026-12-15']['overtime_minutes']);
    }

    public function test_re_importing_replaces_the_row_and_a_later_export_completes_the_punch_out(): void
    {
        $this->upload($this->hr, self::SAMPLE, 'morning.csv')->assertRedirect(route('hr.attendance.index').'#imports')->assertSessionHas('hr_status');

        $first = HrAttendanceImport::query()->sole();
        $this->assertSame(22, $first->rows_read);
        $this->assertSame(22, $first->rows_created);
        $this->assertSame(HrAttendanceImport::UPLOAD, $first->source);
        $this->assertSame(22, HrAttendanceDay::query()->count());

        $this->upload($this->hr, self::SAMPLE, 'morning-again.csv');
        $again = HrAttendanceImport::query()->latest('id')->first();
        $this->assertSame(0, $again->rows_created);
        $this->assertSame(0, $again->rows_updated);
        $this->assertSame(22, $again->rows_unchanged);
        $this->assertSame(22, HrAttendanceDay::query()->count());

        $evening = str_replace(
            '2026/12/15,Sample Person,396,All Users/HEAD OFFICE,Regular Shift,-,10:38:13,-,"Insufficient work time, Missing Punch Out",0:00:00,0:00:00,0:00:00',
            '2026/12/15,Sample Person,396,All Users/HEAD OFFICE,Regular Shift,-,10:38:13,19:40:00,Late,8:00:00,1:01:47,9:01:47',
            self::SAMPLE,
        );
        $this->upload($this->hr, $evening, 'evening.csv');
        $later = HrAttendanceImport::query()->latest('id')->first();
        $this->assertSame(1, $later->rows_updated);
        $this->assertSame(21, $later->rows_unchanged);
        $this->assertSame(22, HrAttendanceDay::query()->count());

        $day = HrAttendanceDay::query()->where('scanner_user_id', '396')->sole();
        $this->assertSame('19:40:00', $day->last_out);
        $this->assertSame(61, $day->overtime_minutes);
        $this->assertSame('Late', $day->scanner_exceptions);
        $this->assertSame($later->id, $day->import_id);

        $this->actingAsStaff($this->hr)->get(route('hr.attendance.index'))->assertOk()->assertSee('evening.csv');
    }

    public function test_hr_does_not_set_or_link_their_own_scanner_id(): void
    {
        $secondHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Huda HR']);

        $this->actingAsStaff($this->hr)->put(route('hr.attendance.scanner-id.update', $this->hr), ['scanner_user_id' => '700'])
            ->assertRedirect(route('hr.people.file', $this->hr).'#change-requests')->assertSessionHas('hr_error', OwnRecord::REFUSED);
        $this->assertNull($this->hr->employeeProfile()->value('scanner_user_id'));

        $this->actingAsStaff($secondHr)->put(route('hr.attendance.scanner-id.update', $this->hr), ['scanner_user_id' => '700'])->assertSessionHas('hr_status');
        $this->assertSame('700', $this->hr->employeeProfile()->value('scanner_user_id'));

        // Nor link the scanner's unlinked days to themselves from the list.
        $this->upload($this->hr, self::SAMPLE, 'daily.csv');
        $this->actingAsStaff($this->hr)->put(route('hr.attendance.links.store'), ['links' => ['396' => $this->hr->id]])->assertSessionHas('hr_error', OwnRecord::REFUSED);
        $this->assertSame(0, HrAttendanceDay::query()->where('user_id', $this->hr->id)->count());
        $this->assertSame('700', $this->hr->employeeProfile()->value('scanner_user_id'));
    }

    public function test_unknown_scanner_ids_are_kept_and_attached_once_hr_links_them(): void
    {
        $known = User::factory()->role(Role::Employee)->create(['name' => 'Kim Known']);
        EmployeeProfile::factory()->create(['user_id' => $known->id, 'scanner_user_id' => '407']);
        $later = User::factory()->role(Role::Employee)->create(['name' => 'Lena Later']);
        $viaFile = User::factory()->role(Role::Employee)->create(['name' => 'Fadi File']);

        $this->upload($this->hr, self::SAMPLE, 'daily.csv');

        $this->assertSame($known->id, HrAttendanceDay::query()->where('scanner_user_id', '407')->value('user_id'));
        $this->assertSame(21, HrAttendanceDay::query()->whereNull('user_id')->count());
        $import = HrAttendanceImport::query()->sole();
        $this->assertCount(21, $import->unmatched());
        $this->assertSame('All Users/HEAD OFFICE', $import->unmatched()['396']['department']);

        $this->actingAsStaff($this->hr)->get(route('hr.attendance.index'))->assertOk()
            ->assertSee('Scanner IDs not linked (21)')
            ->assertSee('Sample Person')
            ->assertSee('All Users/HEAD OFFICE');

        $this->actingAsStaff($this->staff)->put(route('hr.attendance.links.store'), ['links' => ['396' => $later->id]])->assertForbidden();
        $this->actingAsStaff($this->hr)->put(route('hr.attendance.links.store'), ['links' => ['396' => $later->id, '382' => '']])
            ->assertRedirect(route('hr.attendance.index').'#unmatched')->assertSessionHas('hr_status');

        $this->assertSame('396', $later->employeeProfile()->value('scanner_user_id'));
        $this->assertSame($later->id, HrAttendanceDay::query()->where('scanner_user_id', '396')->value('user_id'));
        $this->assertNull(HrAttendanceDay::query()->where('scanner_user_id', '382')->value('user_id'));

        // The staff file links one person; an ID already linked to someone else is refused.
        $this->actingAsStaff($this->staff)->put(route('hr.attendance.scanner-id.update', $viaFile), ['scanner_user_id' => '382'])->assertForbidden();
        $this->actingAsStaff($this->hr)->put(route('hr.attendance.scanner-id.update', $viaFile), ['scanner_user_id' => '396'])
            ->assertSessionHas('hr_error', 'Scanner User ID 396 is already linked to Lena Later. Clear it there first.');
        $this->actingAsStaff($this->hr)->put(route('hr.attendance.scanner-id.update', $viaFile), ['scanner_user_id' => '382'])
            ->assertRedirect(route('hr.people.file', $viaFile).'#attendance')->assertSessionHas('hr_status');
        $this->assertSame($viaFile->id, HrAttendanceDay::query()->where('scanner_user_id', '382')->value('user_id'));
        $this->assertSame(1, AuditLog::query()->where('action', 'hr_attendance_scanner_linked')->where('entity_id', (string) $viaFile->id)->count());

        $this->actingAsStaff($this->hr)->get(route('hr.people.file', $viaFile))->assertOk()->assertSee('Scanner User ID: 382');

        // Clearing the ID detaches the days again.
        $this->actingAsStaff($this->hr)->put(route('hr.attendance.scanner-id.update', $viaFile), ['scanner_user_id' => '']);
        $this->assertNull(HrAttendanceDay::query()->where('scanner_user_id', '382')->value('user_id'));
    }

    public function test_the_name_column_is_never_used_to_match_a_person(): void
    {
        $sameName = User::factory()->role(Role::Employee)->create(['name' => 'Sample Person']);
        $otherName = User::factory()->role(Role::Employee)->create(['name' => 'Rania Real']);
        EmployeeProfile::factory()->create(['user_id' => $otherName->id, 'scanner_user_id' => '396']);

        $this->upload($this->hr, self::SAMPLE, 'daily.csv');

        $this->assertSame(0, HrAttendanceDay::query()->where('user_id', $sameName->id)->count());
        $this->assertSame(['396'], HrAttendanceDay::query()->where('user_id', $otherName->id)->pluck('scanner_user_id')->all());
    }

    public function test_staff_cannot_upload_and_a_file_must_be_a_csv(): void
    {
        $this->upload($this->staff, self::SAMPLE, 'daily.csv')->assertForbidden();
        $this->actingAsStaff($this->hr)->post(route('hr.attendance.imports.store'), ['files' => [UploadedFile::fake()->create('photo.jpg', 10, 'image/jpeg')]])
            ->assertSessionHasErrors('files.0');
        $this->assertSame(0, HrAttendanceImport::query()->count());
    }

    public function test_the_bot_posts_files_with_an_attendance_import_token_only(): void
    {
        $url = route('api.hr.attendance-imports.store');
        $file = fn (): UploadedFile => UploadedFile::fake()->createWithContent('biostar.csv', self::SAMPLE);
        $tokens = app(MachineTokens::class);
        $other = $tokens->issue('Another scope only', 30, [MachineTokens::ABILITY_ATTENDANCE_IMPORT], $this->hr);
        $other['token']->forceFill(['abilities' => ['another_scope']])->save();
        $wrong = $other['plain'];
        $right = $tokens->issue('Attendance', 30, [MachineTokens::ABILITY_ATTENDANCE_IMPORT], $this->hr);

        $this->assertArrayHasKey(MachineTokens::ABILITY_ATTENDANCE_IMPORT, MachineTokens::ABILITIES);

        $this->post($url, ['file' => $file()], ['Accept' => 'application/json'])->assertUnauthorized();
        $this->post($url, ['file' => $file()], ['Authorization' => 'Bearer '.$wrong, 'Accept' => 'application/json'])->assertUnauthorized();
        $this->assertSame(0, HrAttendanceImport::query()->count());

        $first = $this->post($url, ['file' => $file()], ['Authorization' => 'Bearer '.$right['plain'], 'Accept' => 'application/json'])->assertOk();
        $this->assertSame(22, $first->json('rows_read'));
        $this->assertSame(22, $first->json('created'));
        $this->assertSame(0, $first->json('updated'));
        $this->assertSame(0, $first->json('rejected'));
        $this->assertCount(22, $first->json('unmatched_scanner_ids'));
        $this->assertContains('396', $first->json('unmatched_scanner_ids'));

        $import = HrAttendanceImport::query()->findOrFail($first->json('import_id'));
        $this->assertSame(HrAttendanceImport::API, $import->source);
        $this->assertSame($right['token']->id, $import->machine_token_id);
        $this->assertSame($right['user']->id, $import->user_id);
        $this->assertSame('api', HrAttendanceDay::query()->value('source'));
        $this->assertSame(1, AuditLog::query()->where('action', 'hr_attendance_imported')->count());

        $again = $this->post($url, ['file' => $file()], ['Authorization' => 'Bearer '.$right['plain'], 'Accept' => 'application/json'])->assertOk();
        $this->assertSame(0, $again->json('created'));
        $this->assertSame(22, $again->json('unchanged'));
        $this->assertSame(22, HrAttendanceDay::query()->count());

        $this->post($url, [], ['Authorization' => 'Bearer '.$right['plain'], 'Accept' => 'application/json'])->assertUnprocessable();
    }

    public function test_a_changed_overtime_claim_reopens_its_decision_and_an_unchanged_one_keeps_it(): void
    {
        $header = 'Date,Name,User ID,Department,Shift,Leave,In,Out,Exception,Regular hours,Overtime hours,Total Work Hours';
        $file = fn (string $out, string $overtime, string $otherOvertime = '1:00:00'): string => implode("\n", [
            $header,
            '2026/12/14,A,701,D,S,-,08:00:00,'.$out.',-,9:00:00,'.$overtime.',10:00:00',
            '2026/12/14,B,702,D,S,-,08:00:00,19:00:00,-,9:00:00,'.$otherOvertime.',10:00:00',
        ]);

        $this->upload($this->hr, $file('19:00:00', '1:00:00'), 'first.csv');
        HrAttendanceDay::query()->update(['overtime_approved_minutes' => 45, 'overtime_decided_by' => $this->hr->id, 'overtime_decided_at' => now()]);

        $this->upload($this->hr, $file('20:00:00', '2:00:00'), 'second.csv');

        $changed = HrAttendanceDay::query()->where('scanner_user_id', '701')->sole();
        $this->assertSame(120, $changed->overtime_minutes);
        $this->assertNull($changed->overtime_approved_minutes);
        $this->assertNull($changed->overtime_decided_by);
        $this->assertNull($changed->overtime_decided_at);

        $kept = HrAttendanceDay::query()->where('scanner_user_id', '702')->sole();
        $this->assertSame(45, $kept->overtime_approved_minutes);
        $this->assertNotNull($kept->overtime_decided_at);

        $import = HrAttendanceImport::query()->latest('id')->first();
        $this->assertContains('1 overtime decision reopened: the overtime changed, so it is decided again.', $import->error_report['notes']);
        $this->actingAsStaff($this->hr)->get(route('hr.attendance.index'))->assertOk();
    }

    public function test_year_last_dates_are_read_in_one_order_per_file(): void
    {
        $reader = app(BiostarDailyReport::class);
        $header = 'Date,Name,User ID,Department,Shift,Leave,In,Out,Exception,Regular hours,Overtime hours,Total Work Hours';
        $file = fn (string ...$dates): string => $header."\n".implode("\n", array_map(
            fn (string $date, int $index): string => $date.',N,'.(800 + $index).',D,S,-,-,-,Absence,0:00:00,0:00:00,0:00:00',
            $dates,
            array_keys($dates),
        ));

        $dayFirst = $reader->parse($file('03/04/2026', '25/04/2026'), BiostarDailyReport::MONTH_FIRST);
        $this->assertSame(['2026-04-03', '2026-04-25'], array_column($dayFirst['rows'], 'work_date'));
        $this->assertSame(['dmy', 'file'], [$dayFirst['date_order'], $dayFirst['date_order_from']]);

        $monthFirst = $reader->parse($file('03/04/2026', '04/25/2026'));
        $this->assertSame(['2026-03-04', '2026-04-25'], array_column($monthFirst['rows'], 'work_date'));
        $this->assertSame(['mdy', 'file'], [$monthFirst['date_order'], $monthFirst['date_order_from']]);

        $undecided = $reader->parse($file('03/04/2026'), BiostarDailyReport::MONTH_FIRST);
        $this->assertSame(['2026-03-04'], array_column($undecided['rows'], 'work_date'));
        $this->assertSame(['mdy', 'setting'], [$undecided['date_order'], $undecided['date_order_from']]);
        $this->assertSame(['2026-04-03'], array_column($reader->parse($file('03/04/2026'))['rows'], 'work_date'));

        $mixed = $reader->parse($file('25/04/2026', '04/25/2026'));
        $this->assertSame([], $mixed['rows']);
        $this->assertStringContainsString('day first and others month first', $mixed['errors'][0]['message']);

        $yearFirst = $reader->parse($file('2026/04/03'));
        $this->assertSame(['2026-04-03'], array_column($yearFirst['rows'], 'work_date'));
        $this->assertNull($yearFirst['date_order']);

        $this->upload($this->hr, $file('03/04/2026'), 'undecided.csv');
        $this->assertSame('2026-04-03', HrAttendanceDay::query()->sole()->work_date->toDateString());
        $this->actingAsStaff($this->hr)->get(route('hr.attendance.index'))
            ->assertSee('Dates were read day first (DD/MM/YYYY), following the scanner date order setting');
    }

    public function test_scanner_ids_are_one_person_whatever_their_case(): void
    {
        $header = 'Date,Name,User ID,Department,Shift,Leave,In,Out,Exception,Regular hours,Overtime hours,Total Work Hours';
        $row = fn (string $id, string $out): string => $header."\n2026/12/14,N,".$id.',D,S,-,08:00:00,'.$out.',-,0:00:00,0:00:00,0:00:00';

        $this->upload($this->hr, $row('A1', '17:00:00'), 'upper.csv')->assertSessionHas('hr_status');
        $this->upload($this->hr, $row(' a1', '18:00:00'), 'lower.csv')->assertSessionHas('hr_status');

        $day = HrAttendanceDay::query()->sole();
        $this->assertSame('a1', $day->scanner_user_id);
        $this->assertSame('18:00:00', $day->last_out);

        $this->actingAsStaff($this->hr)->put(route('hr.attendance.scanner-id.update', $this->staff), ['scanner_user_id' => 'A1'])->assertSessionHas('hr_status');
        $this->assertSame('a1', $this->staff->employeeProfile()->value('scanner_user_id'));
        $this->assertSame($this->staff->id, $day->fresh()->user_id);

        $this->upload($this->hr, $row('A1', '19:00:00'), 'again.csv');
        $this->assertSame($this->staff->id, HrAttendanceDay::query()->sole()->user_id);
    }

    private function upload(User $user, string $contents, string $name): TestResponse
    {
        return $this->actingAsStaff($user)->post(route('hr.attendance.imports.store'), [
            'files' => [UploadedFile::fake()->createWithContent($name, $contents)],
        ]);
    }
}
