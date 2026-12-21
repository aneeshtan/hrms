<?php

namespace App\Hr\Attendance;

use App\Audit\AuditLogger;
use App\Hr\CompanyFilter;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\Shifts\ShiftFor;
use App\Models\HrAttendanceImport;
use App\Models\HrCompany;
use App\Models\User;
use App\Settings\SettingsStore;
use App\Team\Departments;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Attendance from any time clock's CSV file, besides the door scanner's own report. HR of a company says which column
 * names the person (employee number, scanner ID or email), which holds the date, and either an In and an Out column or
 * one timestamp column with a direction column. The choice is saved per company for the next file. A file is first
 * read into a preview with each row's errors, and saved only when HR confirms.
 *
 * Only people of the chosen company (with its branches) whom HR look after are read; anyone else is a row error. A
 * day's In is the earliest "in" and its Out the latest "out" of the file, read along the person's shift (a punch
 * after midnight on a night shift is the shift's day). Saving the same file again changes nothing; a corrected file
 * corrects the days an earlier file made, and the door scanner's or phone's times are kept where they are earlier or
 * later (App\Hr\Attendance\PunchDays).
 */
final class AttendanceFileImport
{
    public const SETTING = 'hr_attendance_mappings';

    public const MAX_ROWS = 20000;

    public const PERSON_KEYS = ['employee_no' => 'Employee number', 'scanner_id' => 'Scanner ID', 'email' => 'Email'];

    public const DATE_FORMATS = ['Y-m-d' => 'YYYY-MM-DD', 'd/m/Y' => 'DD/MM/YYYY', 'm/d/Y' => 'MM/DD/YYYY', 'd.m.Y' => 'DD.MM.YYYY'];

    public const MODES = ['in_out' => 'An In column and an Out column', 'stamp' => 'One time column with a direction column'];

    /** @var array<string, string> */
    public const DEFAULT_MAPPING = [
        'person_column' => 'Employee No', 'person_key' => 'employee_no', 'date_column' => 'Date', 'date_format' => 'Y-m-d',
        'mode' => 'in_out', 'in_column' => 'In', 'out_column' => 'Out', 'time_column' => 'Time', 'direction_column' => 'Direction',
        'in_word' => 'in', 'out_word' => 'out',
    ];

    public function __construct(
        private readonly SettingsStore $settings,
        private readonly HrAccess $access,
        private readonly CompanyFilter $companies,
        private readonly ShiftFor $shifts,
        private readonly PunchDays $days,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * The columns saved for a company, else the defaults.
     *
     * @return array<string, string>
     */
    public function mappingFor(int $companyId): array
    {
        $saved = (array) ($this->settings->get(self::SETTING, [])['companies'][(string) $companyId] ?? []);

        return array_merge(self::DEFAULT_MAPPING, array_intersect_key(array_map('strval', $saved), self::DEFAULT_MAPPING));
    }

    /** @param  array<string, string|null>  $mapping */
    public function saveMapping(HrCompany $company, array $mapping, User $actor): void
    {
        $this->access->authorizeCompany($actor, $company);
        $saved = (array) $this->settings->get(self::SETTING, []);
        $companies = (array) ($saved['companies'] ?? []);
        $companies[(string) $company->id] = self::clean($mapping);
        $this->settings->set(self::SETTING, ['companies' => $companies], $actor);
    }

    /**
     * Reads a file into the days it would fill and the rows it cannot read, without saving anything.
     *
     * @param  array<string, string|null>  $mapping
     * @return array{days: list<array{user_id: int, name: string, date: string, in: string|null, out: string|null}>, errors: list<array{line: int, message: string}>, read: int}
     */
    public function preview(HrCompany $company, string $contents, array $mapping, User $actor): array
    {
        $this->access->authorizeCompany($actor, $company);
        $mapping = self::clean($mapping);
        $contents = str_replace(["\r\n", "\r"], "\n", preg_replace('/^\xEF\xBB\xBF/', '', $contents) ?? $contents);

        if (str_contains($contents, "\0") || ! mb_check_encoding($contents, 'UTF-8')) {
            throw new LeaveDenied('This is not a text CSV file. Save it from the time clock or a spreadsheet as CSV.');
        }

        $lines = explode("\n", $contents);
        $headerLine = (string) array_shift($lines);
        $delimiter = substr_count($headerLine, ';') > substr_count($headerLine, ',') ? ';' : ',';
        $header = array_map(fn (string $cell): string => mb_strtolower(trim($cell)), str_getcsv($headerLine, $delimiter, '"', ''));
        $columns = array_flip($header);
        $needed = $mapping['mode'] === 'stamp'
            ? [$mapping['person_column'], $mapping['time_column'], $mapping['direction_column']]
            : [$mapping['person_column'], $mapping['date_column'], $mapping['in_column'], $mapping['out_column']];
        $missing = array_values(array_filter($needed, fn (string $name): bool => ! isset($columns[mb_strtolower($name)])));

        if ($missing !== []) {
            throw new LeaveDenied('The first line must be the column headings. Not found: '.implode(', ', $missing).'. The file has: '.implode(', ', array_slice($header, 0, 20)).'.');
        }

        $lines = array_filter($lines, fn (string $line): bool => trim($line) !== '');

        if (count($lines) > self::MAX_ROWS) {
            throw new LeaveDenied('A file holds up to '.self::MAX_ROWS.' rows. Split it by month.');
        }

        $people = $this->people($company, $actor, $mapping['person_key']);
        $errors = [];
        $punches = [];
        $read = 0;

        foreach ($lines as $index => $line) {
            $read++;
            $number = $index + 2;
            $cells = str_getcsv($line, $delimiter, '"', '');
            $cell = fn (string $name): string => trim((string) ($cells[$columns[mb_strtolower($name)]] ?? ''));
            $who = self::personKey($cell($mapping['person_column']), $mapping['person_key']);
            $person = $people[$who] ?? null;

            if ($person === null) {
                $errors[] = ['line' => $number, 'message' => '"'.mb_substr($who, 0, 60).'" is not someone of '.$company->name.' you look after.'];

                continue;
            }

            if ($mapping['mode'] === 'stamp') {
                $moment = self::moment($cell($mapping['time_column']), $mapping['date_format']);
                $direction = mb_strtolower($cell($mapping['direction_column']));
                $direction = match ($direction) {
                    mb_strtolower($mapping['in_word']) => 'in',
                    mb_strtolower($mapping['out_word']) => 'out',
                    default => null,
                };

                if ($moment === null || $direction === null) {
                    $errors[] = ['line' => $number, 'message' => $person->name.': '.($moment === null ? 'the time is not a date and time like 2027-01-04 08:30.' : 'the direction is neither "'.$mapping['in_word'].'" nor "'.$mapping['out_word'].'".')];

                    continue;
                }

                $date = $this->shifts->workDateOf($person, $moment)->toDateString();
                $punches[$person->id.'|'.$date][] = [$direction, $moment->format('H:i:s')];

                continue;
            }

            $date = self::date($cell($mapping['date_column']), $mapping['date_format']);
            $in = self::time($cell($mapping['in_column']));
            $out = self::time($cell($mapping['out_column']));

            if ($date === null || $in === false || $out === false) {
                $errors[] = ['line' => $number, 'message' => $person->name.': '.($date === null ? 'the date is not a date like '.self::DATE_FORMATS[$mapping['date_format']].'.' : 'the In or Out time is not a time like 08:30.')];

                continue;
            }

            if ($in !== null) {
                $punches[$person->id.'|'.$date][] = ['in', $in];
            }

            if ($out !== null) {
                $punches[$person->id.'|'.$date][] = ['out', $out];
            }

            $punches[$person->id.'|'.$date] ??= [];
        }

        $byId = collect($people)->keyBy('id');
        $days = [];

        foreach ($punches as $key => $ofDay) {
            [$userId, $date] = explode('|', $key);
            $person = $byId->get((int) $userId);
            $hours = $this->shifts->day($person, CarbonImmutable::parse($date, 'UTC'));
            usort($ofDay, fn (array $a, array $b): int => [$hours->position($a[1]), $a[1]] <=> [$hours->position($b[1]), $b[1]]);
            $ins = array_values(array_filter($ofDay, fn (array $punch): bool => $punch[0] === 'in'));
            $outs = array_values(array_filter($ofDay, fn (array $punch): bool => $punch[0] === 'out'));

            $days[] = [
                'user_id' => $person->id,
                'name' => $person->name,
                'date' => $date,
                'in' => $ins === [] ? null : $ins[0][1],
                'out' => $outs === [] ? null : $outs[count($outs) - 1][1],
            ];
        }

        usort($days, fn (array $a, array $b): int => [$a['name'], $a['date']] <=> [$b['name'], $b['date']]);

        return ['days' => $days, 'errors' => $errors, 'read' => $read];
    }

    /**
     * Saves what the preview showed.
     *
     * @param  array<string, string|null>  $mapping
     */
    public function save(HrCompany $company, string $contents, string $fileName, array $mapping, User $actor): HrAttendanceImport
    {
        $preview = $this->preview($company, $contents, $mapping, $actor);
        $counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0];
        $people = User::query()->whereIn('id', array_unique(array_column($preview['days'], 'user_id')))->with('employeeProfile')->get()->keyBy('id');

        $import = DB::transaction(function () use ($preview, &$counts, $people, $fileName, $actor): HrAttendanceImport {
            foreach ($preview['days'] as $day) {
                if ($day['in'] === null && $day['out'] === null) {
                    $counts['unchanged']++;

                    continue;
                }

                $person = $people->get($day['user_id']);
                $counts[$this->days->fill($person, $day['date'], PunchDays::IMPORT, $day['in'], $day['out'], replace: true)]++;
                $this->days->fromPhone($person, $day['date']);
            }

            return HrAttendanceImport::query()->create([
                'user_id' => $actor->id,
                'source' => HrAttendanceImport::FILE,
                'file_name' => mb_substr($fileName, 0, 200) ?: 'attendance.csv',
                'rows_read' => $preview['read'],
                'rows_created' => $counts['created'],
                'rows_updated' => $counts['updated'],
                'rows_unchanged' => $counts['unchanged'],
                'rows_rejected' => count($preview['errors']),
                'error_report' => ['errors' => array_slice($preview['errors'], 0, 500), 'unmatched' => [], 'notes' => []],
            ]);
        });

        $this->audit->record('hr_attendance_file_imported', $actor, 'hr_attendance_import', $import->id, null, [
            'company_id' => $company->id,
            'file_name' => $import->file_name,
            'rows_read' => $import->rows_read,
            'created' => $import->rows_created,
            'updated' => $import->rows_updated,
            'unchanged' => $import->rows_unchanged,
            'rejected' => $import->rows_rejected,
        ]);

        return $import;
    }

    /**
     * The people of the company (with its branches) HR look after, by the identifier the file uses.
     *
     * @return array<string, User>
     */
    private function people(HrCompany $company, User $actor, string $personKey): array
    {
        $query = $this->companies->constrain($this->access->managed($actor)->constrainUsers(Departments::staff(User::query())), $company->id)
            ->with('employeeProfile');
        $people = [];

        foreach ($query->get() as $person) {
            $key = match ($personKey) {
                'email' => (string) $person->email,
                'scanner_id' => (string) $person->employeeProfile?->scanner_user_id,
                default => (string) $person->employeeProfile?->employee_no,
            };
            $key = self::personKey($key, $personKey);

            if ($key !== '') {
                $people[$key] = $person;
            }
        }

        return $people;
    }

    private static function personKey(string $value, string $personKey): string
    {
        $value = trim($value);

        return $personKey === 'employee_no' ? mb_strtoupper($value) : mb_strtolower($value);
    }

    /**
     * @param  array<string, string|null>  $mapping
     * @return array<string, string>
     */
    private static function clean(array $mapping): array
    {
        $clean = [];

        foreach (self::DEFAULT_MAPPING as $field => $default) {
            $value = mb_substr(trim((string) ($mapping[$field] ?? '')), 0, 60);
            $clean[$field] = $value === '' ? $default : $value;
        }

        $clean['person_key'] = array_key_exists($clean['person_key'], self::PERSON_KEYS) ? $clean['person_key'] : 'employee_no';
        $clean['date_format'] = array_key_exists($clean['date_format'], self::DATE_FORMATS) ? $clean['date_format'] : 'Y-m-d';
        $clean['mode'] = array_key_exists($clean['mode'], self::MODES) ? $clean['mode'] : 'in_out';

        return $clean;
    }

    private static function date(string $value, string $format): ?string
    {
        $order = match ($format) {
            'Y-m-d' => ['y', 'm', 'd'],
            'm/d/Y' => ['m', 'd', 'y'],
            default => ['d', 'm', 'y'],
        };

        if (preg_match('#^(\d{1,4})[/\-.](\d{1,2})[/\-.](\d{1,4})$#', trim($value), $m) !== 1) {
            return null;
        }

        $parts = array_combine($order, [$m[1], $m[2], $m[3]]);

        if (strlen($parts['y']) !== 4 || ! checkdate((int) $parts['m'], (int) $parts['d'], (int) $parts['y'])) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', (int) $parts['y'], (int) $parts['m'], (int) $parts['d']);
    }

    /** A blank time as null, "08:30" or "08:30:15" as HH:MM:SS, anything else as false. */
    private static function time(string $value): string|false|null
    {
        if ($value === '' || $value === '-') {
            return null;
        }

        if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?$/', $value, $m) !== 1) {
            return false;
        }

        return sprintf('%02d:%02d:%02d', (int) $m[1], (int) $m[2], (int) ($m[3] ?? 0));
    }

    /** "2027-01-04 08:30", "04/01/2027 08:30:15" or "2027-01-04T08:30" as a moment of local time. */
    private static function moment(string $value, string $format): ?CarbonImmutable
    {
        $parts = preg_split('/[ T]+/', trim($value), 2);

        if (count($parts) !== 2) {
            return null;
        }

        $date = self::date($parts[0], $format);
        $time = self::time($parts[1]);

        return $date === null || ! is_string($time) ? null : CarbonImmutable::parse($date.' '.$time, 'UTC');
    }
}
