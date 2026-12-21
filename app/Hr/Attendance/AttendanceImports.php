<?php

namespace App\Hr\Attendance;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Models\EmployeeProfile;
use App\Models\HrAttendanceDay;
use App\Models\HrAttendanceImport;
use App\Models\HrClockPunch;
use App\Models\MachineApiToken;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reads door scanner Daily report files into attendance, from the Attendance page or from a bot. One row is
 * kept per scanner User ID and day: importing the same person and day again replaces the row (so a morning export
 * with only the In time is completed by a later one), and a file sent twice changes nothing. A scanner ID nobody is
 * linked to is kept too, and attached as soon as HR links it to a person. Scanner IDs are kept trimmed and in lower
 * case. When a later file changes the overtime of a day whose overtime was already decided, the decision is cleared so
 * the new claim is decided again. A day that also has phone clock-ins keeps the earliest In and latest Out of both, and
 * the day lists the sources that filled it.
 */
final class AttendanceImports
{
    public function __construct(
        private readonly BiostarDailyReport $report,
        private readonly AuditLogger $audit,
        private readonly AttendanceDigest $digest,
        private readonly AttendanceSettings $settings,
        private readonly HrAccess $access,
        private readonly PunchDays $punchDays,
    ) {}

    /**
     * @param  string  $source  HrAttendanceImport::UPLOAD or ::API.
     */
    public function import(string $contents, string $fileName, string $source, User $actor, ?MachineApiToken $token = null): HrAttendanceImport
    {
        $this->settings->forget();
        $parsed = $this->report->parse($contents, $this->settings->scannerDateOrder());
        $rows = $parsed['rows'];
        $now = now();

        $import = DB::transaction(function () use ($rows, $parsed, $fileName, $source, $actor, $token, $now): HrAttendanceImport {
            $import = HrAttendanceImport::query()->create([
                'user_id' => $actor->id,
                'machine_token_id' => $token?->id,
                'source' => $source,
                'file_name' => mb_substr($fileName, 0, 200) ?: 'attendance.csv',
                'rows_read' => $parsed['read'],
                'rows_rejected' => count($parsed['errors']),
            ]);

            $linked = EmployeeProfile::query()
                ->whereIn('scanner_user_id', array_unique(array_column($rows, 'scanner_user_id')))
                ->get(['user_id', 'scanner_user_id'])
                ->mapWithKeys(fn (EmployeeProfile $profile): array => [BiostarDailyReport::scannerId((string) $profile->scanner_user_id) => $profile->user_id]);
            $existing = $this->existing($rows);
            $counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'reopened' => 0];
            $unmatched = [];

            foreach ($rows as $key => $row) {
                $userId = $linked->get($row['scanner_user_id']);

                if ($userId === null) {
                    $unmatched[$row['scanner_user_id']] = ['name' => $row['name'], 'department' => $row['department']];
                }

                $values = array_intersect_key($row, array_flip(HrAttendanceDay::SCANNER_FIELDS));
                $day = $existing->get($key);

                if ($day === null) {
                    HrAttendanceDay::query()->create($values + [
                        'user_id' => $userId,
                        'scanner_user_id' => $row['scanner_user_id'],
                        'work_date' => $row['work_date'],
                        'source' => $source,
                        'sources' => PunchDays::SCANNER,
                        'imported_at' => $now,
                        'import_id' => $import->id,
                    ]);
                    $counts['created']++;

                    continue;
                }

                $changed = array_filter($values, fn (mixed $value, string $field): bool => $day->getAttribute($field) !== $value, ARRAY_FILTER_USE_BOTH);

                if ($changed === [] && $day->user_id === $userId) {
                    $counts['unchanged']++;

                    continue;
                }

                $reopen = array_key_exists('overtime_minutes', $changed) && ($day->overtime_decided_at !== null || $day->overtime_approved_minutes !== null);
                $day->update($values + ['user_id' => $userId, 'source' => $source, 'sources' => PunchDays::withSource($day->sources ?? PunchDays::sourceName($day->source), PunchDays::SCANNER), 'imported_at' => $now, 'import_id' => $import->id]
                    + ($reopen ? ['overtime_approved_minutes' => null, 'overtime_decided_by' => null, 'overtime_decided_at' => null] : []));
                $counts[$changed === [] ? 'unchanged' : 'updated']++;
                $counts['reopened'] += $reopen ? 1 : 0;
            }

            $import->update([
                'rows_created' => $counts['created'],
                'rows_updated' => $counts['updated'],
                'rows_unchanged' => $counts['unchanged'],
                'rows_rejected' => count($parsed['errors']),
                'error_report' => ['errors' => $parsed['errors'], 'unmatched' => $unmatched, 'notes' => self::notes($parsed, $counts['reopened'])],
            ]);

            return $import;
        });

        $this->audit->record('hr_attendance_imported', $actor, 'hr_attendance_import', $import->id, null, [
            'source' => $source,
            'file_name' => $import->file_name,
            'machine_token_id' => $token?->id,
            'rows_read' => $import->rows_read,
            'created' => $import->rows_created,
            'updated' => $import->rows_updated,
            'unchanged' => $import->rows_unchanged,
            'rejected' => $import->rows_rejected,
            'unmatched' => count($import->unmatched()),
            'notes' => $import->error_report['notes'] ?? [],
        ]);

        $this->layPhonePunches($rows);

        $yesterday = LeaveDesk::today()->subDay()->toDateString();

        if (collect($rows)->contains(fn (array $row): bool => $row['work_date'] === $yesterday)) {
            $this->digest->sendFor(LeaveDesk::today()->subDay(), $import);
        }

        return $import;
    }

    /**
     * Lays phone clock-ins back over the days a file just filled, so the earliest In and latest Out of both count.
     *
     * @param  array<string, array{scanner_user_id: string, work_date: string}>  $rows
     */
    private function layPhonePunches(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $dates = array_column($rows, 'work_date');
        $userIds = EmployeeProfile::query()->whereIn('scanner_user_id', array_unique(array_column($rows, 'scanner_user_id')))->pluck('user_id');
        $punched = HrClockPunch::query()
            ->whereIn('user_id', $userIds)
            ->whereDate('work_date', '>=', min($dates))
            ->whereDate('work_date', '<=', max($dates))
            ->select('user_id', 'work_date')
            ->distinct()
            ->get();

        foreach ($punched as $punch) {
            $person = User::query()->with('employeeProfile')->find($punch->user_id);

            if ($person !== null) {
                $this->punchDays->fromPhone($person, $punch->work_date->toDateString());
            }
        }
    }

    /**
     * Links a scanner User ID to a person, or clears it with null, and attaches the days kept for it. A scanner ID
     * belongs to one person at most.
     */
    public function link(User $person, ?string $scannerId, User $actor): void
    {
        $scannerId = $scannerId === null ? null : BiostarDailyReport::scannerId($scannerId);
        $scannerId = $scannerId === '' ? null : $scannerId;

        if ($scannerId !== null && preg_match('/^[A-Za-z0-9._-]{1,40}$/', $scannerId) !== 1) {
            throw new LeaveDenied('A scanner User ID is letters, digits, dots, dashes or underscores, up to 40 characters.');
        }

        $holder = $scannerId === null ? null : EmployeeProfile::query()->where('scanner_user_id', $scannerId)->where('user_id', '!=', $person->id)->with('user:id,name')->first();

        if ($holder !== null) {
            $named = $holder->user !== null && $this->access->managesPerson($actor, $holder->user);

            throw new LeaveDenied('Scanner User ID '.$scannerId.' is already linked to '.($named ? $holder->user->name.'. Clear it there first.' : 'someone else. Ask HR for the whole group.'));
        }

        $profile = EmployeeProfile::query()->firstOrNew(['user_id' => $person->id]);
        $before = $profile->scanner_user_id;

        if ($before === $scannerId) {
            return;
        }

        DB::transaction(function () use ($profile, $person, $scannerId, $before): void {
            $profile->scanner_user_id = $scannerId;
            $profile->save();

            if ($before !== null) {
                HrAttendanceDay::query()->where('scanner_user_id', $before)->update(['user_id' => null]);
            }

            if ($scannerId !== null) {
                HrAttendanceDay::query()->where('scanner_user_id', $scannerId)->update(['user_id' => $person->id]);
            }
        });

        $this->audit->record('hr_attendance_scanner_linked', $actor, 'user', $person->id, ['scanner_user_id' => $before], ['scanner_user_id' => $scannerId]);
    }

    /**
     * The scanner IDs seen in imports and not linked to anyone, with the name and department the latest file gave,
     * how many days are kept and the last of them.
     *
     * @return Collection<int, array{scanner_user_id: string, name: string, department: string, days: int, last: string}>
     */
    public function unmatched(): Collection
    {
        $ids = HrAttendanceDay::query()
            ->whereNull('user_id')
            ->select('scanner_user_id', DB::raw('count(*) as days'), DB::raw('max(work_date) as last_date'))
            ->groupBy('scanner_user_id')
            ->orderBy('scanner_user_id')
            ->limit(300)
            ->get();

        if ($ids->isEmpty()) {
            return collect();
        }

        $seen = [];

        foreach (HrAttendanceImport::query()->latest('id')->limit(60)->get(['id', 'error_report']) as $import) {
            $seen += $import->unmatched();
        }

        return $ids->map(fn ($row): array => [
            'scanner_user_id' => (string) $row->scanner_user_id,
            'name' => $seen[$row->scanner_user_id]['name'] ?? '',
            'department' => $seen[$row->scanner_user_id]['department'] ?? '',
            'days' => (int) $row->days,
            'last' => substr((string) $row->last_date, 0, 10),
        ])->values();
    }

    /**
     * What the import summary says besides the counts: the order the dates were read in, and the overtime decisions a
     * changed claim reopened.
     *
     * @param  array{date_order: string|null, date_order_from: string|null}  $parsed
     * @return list<string>
     */
    private static function notes(array $parsed, int $reopened): array
    {
        $notes = [];

        if ($parsed['date_order'] !== null) {
            $notes[] = 'Dates were read '.($parsed['date_order'] === BiostarDailyReport::MONTH_FIRST ? 'month first (MM/DD/YYYY)' : 'day first (DD/MM/YYYY)')
                .($parsed['date_order_from'] === 'file' ? ', as the dates in the file show.' : ', following the scanner date order setting, because no date in the file shows the order.');
        }

        if ($reopened > 0) {
            $notes[] = $reopened.' overtime '.($reopened === 1 ? 'decision' : 'decisions').' reopened: the overtime changed, so it is decided again.';
        }

        return $notes;
    }

    /**
     * The rows already kept for the people and days of a file, by "scanner id|Y-m-d".
     *
     * @param  array<string, array{scanner_user_id: string, work_date: string}>  $rows
     * @return Collection<string, HrAttendanceDay>
     */
    private function existing(array $rows): Collection
    {
        if ($rows === []) {
            return collect();
        }

        $dates = array_column($rows, 'work_date');

        return HrAttendanceDay::query()
            ->whereIn('scanner_user_id', array_unique(array_column($rows, 'scanner_user_id')))
            ->whereDate('work_date', '>=', min($dates))
            ->whereDate('work_date', '<=', max($dates))
            ->lockForUpdate()
            ->get()
            ->keyBy(fn (HrAttendanceDay $day): string => BiostarDailyReport::scannerId($day->scanner_user_id).'|'.$day->work_date->toDateString());
    }
}
