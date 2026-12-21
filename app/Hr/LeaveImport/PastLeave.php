<?php

namespace App\Hr\LeaveImport;

use App\Audit\AuditLogger;
use App\Auth\Role;
use App\Branding\Branding;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\LeaveRules\LeaveCalendar;
use App\Hr\LeaveRules\LeaveRule;
use App\Hr\LeaveRules\LeaveTypes;
use App\Hr\LeaveStatus;
use App\Hr\LeaveType;
use App\Hr\OwnRecord;
use App\Hr\Reports\BulkUpload;
use App\Models\HrLeaveImport;
use App\Models\HrLeaveType;
use App\Models\HrPayrollRun;
use App\Models\LeaveAdjustment;
use App\Models\LeaveRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Loading leave already taken from one CSV file, so balances, attendance, reports and payroll see the real dates. A
 * file is checked first, which lists every row with its days and problems and saves nothing. Saving checks it again
 * and, only when no row has a problem, creates every request at once as approved by the importer and marked as
 * imported. Nobody is notified: an import can make hundreds of requests. A whole import can be undone, which cancels
 * its requests.
 *
 * HR scoped to a country or company import only the leave of the people they look after: a row for anyone else reads
 * exactly like an email or number nobody has (so the check never names them) and is never saved, and they undo only
 * imports whose leave is all for their people.
 *
 * Dates written with slashes are read one way for the whole file: month/day when a date can only be month/day (its
 * second number is above 12), otherwise day/month. A file that has both kinds is refused.
 */
final class PastLeave
{
    public const MAX_ROWS = 2000;

    /** The columns of the template, in order. */
    public const COLUMNS = ['email', 'employee_no', 'leave_type', 'from', 'to', 'half_day', 'note'];

    private const REQUIRED = ['leave_type', 'from', 'to'];

    private const HALF_DAYS = ['am' => 'Morning half day', 'pm' => 'Afternoon half day'];

    private const NOTE_LENGTH = 400;

    /** How many earlier imports the page lists. */
    public const RECENT = 10;

    /** The longest stretch one row may cover, in calendar days. */
    public const MAX_RANGE_DAYS = 366;

    /** Only one import is saved or undone at a time, so two clicks cannot both pass the overlap check. */
    private const LOCK = 'hr-leave-import';

    private const SLASH_DATE = '#^(\d{1,2})/(\d{1,2})/(\d{4})$#';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly LeaveTypes $types,
        private readonly LeaveCalendar $calendar,
        private readonly LeaveDesk $desk,
        private readonly OwnRecord $ownRecord,
        private readonly HrAccess $access,
    ) {}

    /** The empty file HR fills in: one line of column names, readable by Excel. */
    public function template(): string
    {
        return "\u{FEFF}".implode(',', self::COLUMNS)."\r\n";
    }

    /**
     * The kinds of leave a file may name, for the page: the built-in ones for everyone and each kind HR entered, with
     * where it applies. Comp off is left out: it is drawn from earned credit, not loaded from a file.
     *
     * @return list<array{key: string, label: string, applies: string}>
     */
    public function keys(): array
    {
        $keys = [];

        foreach (LeaveType::cases() as $type) {
            if ($type !== LeaveType::CompOff) {
                $keys[] = ['key' => $type->value, 'label' => $type->label(), 'applies' => 'Everyone'];
            }
        }

        $entered = HrLeaveType::query()
            ->with('company:id,name')
            ->where('status', HrLeaveType::CONFIRMED)
            ->where('is_active', true)
            ->where('key', '!=', LeaveType::CompOff->value)
            ->orderBy('key')
            ->get();

        foreach ($entered as $row) {
            $keys[] = [
                'key' => $row->key,
                'label' => $row->label,
                'applies' => $row->company?->name ?? ($row->country !== null ? 'Staff in '.$row->country : 'Everyone'),
            ];
        }

        return $keys;
    }

    /**
     * Reads the text of an uploaded CSV file into rows. Commas and semicolons both work as the separator, and column
     * names may be written with spaces or capitals.
     *
     * @return list<array{row: int, cells: array<string, string>}> The row number is the line in the file, counting the heading as 1.
     *
     * @throws LeaveDenied when the file cannot be used at all
     */
    public function read(string $contents): array
    {
        $contents = preg_replace('/^\x{FEFF}/u', '', mb_check_encoding($contents, 'UTF-8') ? $contents : mb_convert_encoding($contents, 'UTF-8', 'Windows-1252')) ?? '';
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, $contents);
        rewind($stream);

        $firstLine = (string) strtok($contents, "\r\n");
        $separator = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';
        $heading = fgetcsv($stream, null, $separator, '"', '');

        if ($heading === false || $heading === [null]) {
            fclose($stream);

            throw new LeaveDenied('The file is empty. Download the template, fill it in and upload it again.');
        }

        $columns = array_map(fn (?string $name): string => str_replace([' ', '-'], '_', strtolower(trim((string) $name))), $heading);
        $unknown = array_values(array_diff(array_filter($columns, fn (string $name): bool => $name !== ''), self::COLUMNS));
        $missing = array_values(array_diff(self::REQUIRED, $columns));

        if (! in_array('email', $columns, true) && ! in_array('employee_no', $columns, true)) {
            $missing[] = 'email';
        }

        if ($unknown !== [] || $missing !== []) {
            fclose($stream);

            throw new LeaveDenied(
                ($missing !== [] ? 'The file has no column called '.implode(' or ', $missing).'. ' : 'The file has a column this upload does not use: '.implode(', ', $unknown).'. ')
                .'Use the past leave template without renaming its columns.'
            );
        }

        $rows = [];
        $line = 1;

        while (($cells = fgetcsv($stream, null, $separator, '"', '')) !== false) {
            $line++;
            $named = array_fill_keys(self::COLUMNS, '');

            foreach ($columns as $index => $column) {
                if ($column !== '') {
                    $named[$column] = trim((string) ($cells[$index] ?? ''));
                }
            }

            if (implode('', $named) === '') {
                continue;
            }

            if (count($rows) >= self::MAX_ROWS) {
                fclose($stream);

                throw new LeaveDenied('The file has more than '.number_format(self::MAX_ROWS).' rows. Split it into smaller files.');
            }

            $rows[] = ['row' => $line, 'cells' => $named];
        }

        fclose($stream);

        if ($rows === []) {
            throw new LeaveDenied('The file has column names but no rows under them.');
        }

        return $rows;
    }

    /**
     * Checks every row and saves nothing. Each row comes back with what it would save and its problems; a warning
     * is not a problem and does not stop the file.
     *
     * @param  list<array{row: int, cells: array<string, string>}>  $rows
     * @return array{rows: list<array{row: int, user_id: int|null, name: string, type: string, type_label: string, from: string|null, to: string|null, half_day: string|null, note: string|null, days: float|null, problems: list<string>, warnings: list<string>}>, total: int, with_errors: int, people: int, days: float, dates: string|null}
     *
     * @throws LeaveDenied when the file mixes day/month and month/day dates
     */
    public function check(array $rows, User $actor): array
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);

        $order = $this->dateOrder($rows);

        $this->types->forget();
        $this->calendar->forget();
        $today = LeaveDesk::today();
        $people = $this->access->managed($actor)->constrainUsers(User::query())
            ->where(fn ($users) => $users->whereNull('role')->orWhere('role', '!=', Role::MachineService->value))
            ->with(['employeeProfile', 'staffProfile'])
            ->get();
        $byEmail = $people->keyBy(fn (User $person): string => strtolower((string) $person->email));
        $byNumber = $people->filter(fn (User $person): bool => $person->employeeProfile?->employee_no !== null)
            ->keyBy(fn (User $person): string => strtolower((string) $person->employeeProfile->employee_no));
        $named = [];

        foreach ($rows as $row) {
            $ignored = [];
            $named[] = $this->person($row['cells'], $byEmail, $byNumber, $ignored)?->id;
        }

        $onFile = LeaveRequest::query()
            ->whereIn('user_id', array_values(array_unique(array_filter($named))))
            ->whereIn('status', [LeaveStatus::Pending->value, LeaveStatus::Approved->value])
            ->whereDate('starts_on', '<=', $today->toDateString())
            ->get()
            ->groupBy('user_id');
        $sentRuns = $this->sentRuns();
        $carried = $this->carriedForward();

        /** @var array<int, list<array{row: int, from: string, to: string}>> $inFile */
        $inFile = [];
        $checked = [];

        foreach ($rows as $row) {
            $cells = $row['cells'];
            $problems = [];
            $warnings = [];
            $person = $this->person($cells, $byEmail, $byNumber, $problems);

            if ($person !== null && ! $this->access->managesPerson($actor, $person)) {
                $problems[] = 'This person is outside the people you look after, so their leave is not imported here.';
                $person = null;
            }

            if ($person !== null) {
                if (! $person->is_active) {
                    $problems[] = 'This account is disabled. Leave is imported for active staff only.';
                }

                if (! $this->ownRecord->mayKeep($actor, $person)) {
                    $problems[] = 'You cannot import your own leave. Ask another HR holder.';
                }

                if ($person->employeeProfile?->isConsultant()) {
                    $problems[] = 'Leave does not apply to consultants.';
                }
            }

            $rule = $this->rule($person, $cells['leave_type'] ?? '', $problems);
            $from = $this->date($cells['from'] ?? '', 'from', $order['order'], $problems);
            $to = $this->date($cells['to'] ?? '', 'to', $order['order'], $problems);
            $half = strtolower($cells['half_day'] ?? '');
            $note = ($cells['note'] ?? '') === '' ? null : $cells['note'];
            $days = null;

            if ($half !== '' && ! isset(self::HALF_DAYS[$half])) {
                $problems[] = 'half_day: leave it empty, or write am or pm.';
                $half = '';
            }

            if ($note !== null && mb_strlen($note) > self::NOTE_LENGTH) {
                $problems[] = 'note: this is longer than '.self::NOTE_LENGTH.' characters.';
            }

            if ($from !== null && $to !== null) {
                if ($to->lessThan($from)) {
                    $problems[] = 'to is before from.';
                } elseif ($from->diffInDays($to) + 1 > self::MAX_RANGE_DAYS) {
                    $problems[] = 'This row covers more than '.self::MAX_RANGE_DAYS.' days. Check the dates, or split it into one row per stretch of leave.';
                } else {
                    $theirToday = $person === null ? $today : $this->desk->todayFor($person);

                    if ($from->greaterThan($theirToday) || $to->greaterThan($theirToday)) {
                        $problems[] = 'Only leave already taken is imported, and a date is after today ('.$theirToday->format('j M Y').'). The person asks for future leave on HR Centre.';
                    }

                    if ($half !== '' && ! $from->equalTo($to)) {
                        $problems[] = 'A half day is for a single date: from and to must be the same.';
                    }

                    if ($half !== '' && $rule !== null && ! $rule->halfDayAllowed) {
                        $problems[] = $rule->label.' cannot be taken as a half day.';
                    }

                    $joined = $person?->employeeProfile?->joined_on ?? $person?->staffProfile?->joined_on;

                    if ($joined !== null && $from->toDateString() < $joined->format('Y-m-d')) {
                        $problems[] = 'This is before '.$person->name.' joined, on '.CarbonImmutable::parse($joined->format('Y-m-d'))->format('j M Y').'.';
                    }

                    if ($person !== null && $rule !== null) {
                        $days = $this->calendar->days($person, $from, $to, $half !== '' && $from->equalTo($to), $rule->counting);

                        if ($days <= 0) {
                            $problems[] = 'These dates have no working days for this person: they fall on a weekend or a public holiday.';
                        }

                        foreach ($this->paidMonthsSent($person, $rule, $from, $to, $sentRuns) as $month) {
                            $warnings[] = 'Payroll for '.$month.' is already sent, so these '.($rule->paid === 'half' ? 'half-paid' : 'unpaid').' days will not change it. Settle them with the payroll provider by hand.';
                        }
                    }

                    if ($person !== null) {
                        foreach ($this->carriedYears($person->id, $from, $to, $carried) as $year) {
                            $problems[] = 'Leave in '.$year.' after its carry forward was made: undo the '.($year + 1).' carry forward first, or record this as a balance adjustment.';
                        }

                        $this->overlaps($person, $from, $to, $row['row'], $onFile, $inFile, $problems);
                        $inFile[$person->id][] = ['row' => $row['row'], 'from' => $from->toDateString(), 'to' => $to->toDateString()];
                    }
                }
            }

            $checked[] = [
                'row' => $row['row'],
                'user_id' => $person?->id,
                'name' => $person?->name ?? ($cells['email'] ?: $cells['employee_no'] ?? ''),
                'type' => $rule?->key ?? ($cells['leave_type'] ?? ''),
                'type_label' => $rule?->label ?? ($cells['leave_type'] ?? ''),
                'from' => $from?->toDateString(),
                'to' => $to?->toDateString(),
                'half_day' => $half === '' ? null : $half,
                'note' => $note,
                'days' => $days,
                'problems' => $problems,
                'warnings' => $warnings,
            ];
        }

        $good = array_filter($checked, fn (array $row): bool => $row['problems'] === []);

        return [
            'rows' => $checked,
            'total' => count($checked),
            'with_errors' => count($checked) - count($good),
            'people' => count(array_unique(array_column($good, 'user_id'))),
            'days' => (float) array_sum(array_column($good, 'days')),
            'dates' => $order['note'],
        ];
    }

    /**
     * How the file writes dates with slashes, decided once for the whole file. A date whose second number is above 12
     * can only be month/day, one whose first number is above 12 only day/month. When no date settles it, day/month is
     * used and the note says so.
     *
     * @param  list<array{row: int, cells: array<string, string>}>  $rows
     * @return array{order: 'dm'|'md', note: string|null}
     *
     * @throws LeaveDenied when the file has dates of both kinds
     */
    public function dateOrder(array $rows): array
    {
        $dayFirst = null;
        $monthFirst = null;
        $unclear = false;

        foreach ($rows as $row) {
            foreach (['from', 'to'] as $column) {
                $value = $row['cells'][$column] ?? '';

                if (preg_match(self::SLASH_DATE, $value, $parts) !== 1) {
                    continue;
                }

                [$first, $second] = [(int) $parts[1], (int) $parts[2]];

                if ($second > 12 && $first <= 12) {
                    $monthFirst ??= $value;
                } elseif ($first > 12 && $second <= 12) {
                    $dayFirst ??= $value;
                } elseif ($first !== $second && $first <= 12) {
                    $unclear = true;
                }
            }
        }

        if ($dayFirst !== null && $monthFirst !== null) {
            throw new LeaveDenied('The file mixes day/month dates (such as '.$dayFirst.') with month/day dates (such as '.$monthFirst.'). Write every date the same way, best as YYYY-MM-DD, and upload the file again.');
        }

        if ($monthFirst !== null) {
            return ['order' => 'md', 'note' => 'Dates with slashes were read as month/day, because '.$monthFirst.' can only be read that way.'];
        }

        return ['order' => 'dm', 'note' => $unclear && $dayFirst === null
            ? 'Dates like 03/04/2026 were read as day/month (3 April 2026). If the file writes the month first, change those dates to YYYY-MM-DD and check it again.'
            : null];
    }

    /**
     * Checks the rows again and, when none has a problem, saves every one of them in one go as approved leave.
     *
     * @param  list<array{row: int, cells: array<string, string>}>  $rows
     *
     * @throws LeaveDenied when any row has a problem; nothing is saved then
     */
    public function save(array $rows, User $actor, ?string $fileName = null): HrLeaveImport
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);

        try {
            $import = Cache::lock(self::LOCK, 120)->block(30, fn (): HrLeaveImport => DB::transaction(fn (): HrLeaveImport => $this->store($rows, $actor, $fileName)));
        } catch (LockTimeoutException) {
            throw new LeaveDenied('Another import is being saved or undone. Try again in a minute.');
        }

        $this->audit->record('hr_leave_imported', $actor, 'hr_leave_import', $import->id, null, [
            'requests' => $import->requests,
            'people' => $import->people,
            'days' => $import->days,
        ], [
            'request_ids' => $import->leaveRequests()->pluck('id')->all(),
            'file_name' => $import->file_name,
        ]);

        return $import;
    }

    /**
     * Runs the whole check, overlaps with leave already on file included, and creates the import and its requests.
     * Called inside the import lock and a transaction, so a second save of the same file sees the first one's leave.
     *
     * @param  list<array{row: int, cells: array<string, string>}>  $rows
     *
     * @throws LeaveDenied when any row has a problem
     */
    private function store(array $rows, User $actor, ?string $fileName): HrLeaveImport
    {
        $checked = $this->check($rows, $actor);

        if ($checked['with_errors'] > 0) {
            $first = collect($checked['rows'])->first(fn (array $row): bool => $row['problems'] !== []);

            throw new LeaveDenied(($checked['with_errors'] === 1 ? '1 row has' : $checked['with_errors'].' rows have').' a problem, so nothing was saved. Row '.$first['row'].': '.$first['problems'][0].' Correct the file and check it again.');
        }

        $import = HrLeaveImport::query()->create([
            'imported_by' => $actor->id,
            'requests' => $checked['total'],
            'people' => $checked['people'],
            'days' => $checked['days'],
            'file_name' => $fileName === null ? null : mb_substr($fileName, 0, 200),
        ]);
        $now = now();

        foreach ($checked['rows'] as $row) {
            LeaveRequest::query()->create([
                'user_id' => $row['user_id'],
                'type' => $row['type'],
                'starts_on' => $row['from'],
                'ends_on' => $row['to'],
                'half_day' => $row['half_day'] !== null,
                'days' => $row['days'],
                'reason' => $this->reason($row['half_day'], $row['note']),
                'status' => LeaveStatus::Approved,
                'decided_by' => $actor->id,
                'decided_at' => $now,
                'decision_note' => 'Imported from a file of past leave',
                'leave_import_id' => $import->id,
            ]);
        }

        return $import;
    }

    /**
     * Cancels every request an import made that is still approved, one by one the way HR cancels leave (each with its
     * own audit entry, nobody notified), and marks the import undone. Refused when the import has the undoer's own
     * leave, or leave in a year whose carry forward was already made.
     *
     * @return array{cancelled: int, warnings: list<string>} How many requests were cancelled, and the payroll months already sent that they touch.
     *
     * @throws LeaveDenied when the import cannot be undone
     */
    public function undo(HrLeaveImport $import, User $actor): array
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);

        try {
            return Cache::lock(self::LOCK, 120)->block(30, fn (): array => $this->cancelAll($import, $actor));
        } catch (LockTimeoutException) {
            throw new LeaveDenied('Another import is being saved or undone. Try again in a minute.');
        }
    }

    /**
     * @return array{cancelled: int, warnings: list<string>}
     *
     * @throws LeaveDenied when the import cannot be undone
     */
    private function cancelAll(HrLeaveImport $import, User $actor): array
    {
        $import->refresh();

        if ($import->undone_at !== null) {
            throw new LeaveDenied('This import was already undone.');
        }

        $requests = $import->leaveRequests()
            ->where('status', LeaveStatus::Approved->value)
            ->with('user.employeeProfile')
            ->orderBy('id')
            ->get();

        if ($requests->contains(fn (LeaveRequest $request): bool => $request->user === null ? ! $this->access->managesGroup($actor) : ! $this->access->managesPerson($actor, $request->user))) {
            throw new LeaveDenied('This import has leave of people outside those you look after, so HR who look after all of them undo it.');
        }

        if ($requests->contains(fn (LeaveRequest $request): bool => ! $this->ownRecord->mayKeep($actor, $request->user_id))) {
            throw new LeaveDenied('This import has your own leave in it, so you cannot undo it. Ask another HR holder.');
        }

        $carried = $this->carriedForward();
        $blocked = [];

        foreach ($requests as $request) {
            foreach ($this->carriedYears($request->user_id, $request->starts_on, $request->ends_on, $carried) as $year) {
                $blocked[$year][$request->user_id] = $request->user?->name ?? 'Person #'.$request->user_id;
            }
        }

        if ($blocked !== []) {
            ksort($blocked);
            $year = array_key_first($blocked);

            throw new LeaveDenied('This import has leave in '.$year.' for '.implode(', ', $blocked[$year]).', and the '.($year + 1).' carry forward was already made: undo the '.($year + 1).' carry forward first, or record the change as a balance adjustment.');
        }

        $this->types->forget();
        $sentRuns = $this->sentRuns();
        $warnings = [];

        foreach ($requests as $request) {
            $rule = $request->user === null ? null : ($this->types->for($request->user)[$request->type->value] ?? null);

            if ($rule !== null) {
                foreach ($this->paidMonthsSent($request->user, $rule, $request->starts_on, $request->ends_on, $sentRuns) as $month) {
                    $warnings[] = 'Payroll for '.$month.' is already sent, so cancelling '.$request->user->name.'\'s '.($rule->paid === 'half' ? 'half-paid' : 'unpaid').' leave will not change it. Settle it with the payroll provider by hand.';
                }
            }
        }

        DB::transaction(function () use ($import, $actor, $requests): void {
            foreach ($requests as $request) {
                $this->desk->cancel($request, $actor);
            }

            $import->update(['undone_by' => $actor->id, 'undone_at' => now()]);
        });

        $ids = $requests->pluck('id')->all();
        $this->audit->record('hr_leave_import_undone', $actor, 'hr_leave_import', $import->id, ['undone_at' => null], ['cancelled' => count($ids)], ['request_ids' => $ids]);

        return ['cancelled' => count($ids), 'warnings' => array_values(array_unique($warnings))];
    }

    /**
     * The latest imports, newest first: all of them, or with an actor given only those with leave of at least one
     * person the actor looks after.
     *
     * @return Collection<int, HrLeaveImport>
     */
    public function recent(?User $actor = null): Collection
    {
        $scope = $actor === null ? null : $this->access->managed($actor);

        return HrLeaveImport::query()
            ->when($scope !== null && ! $scope->isAll(), fn ($imports) => $imports->whereHas('leaveRequests', fn ($requests) => $scope->constrainByUser($requests, 'user_id')))
            ->with(['importer:id,name', 'undoer:id,name'])->latest('id')->limit(self::RECENT)->get();
    }

    /**
     * The person a row names, by email or, failing that, employee number.
     *
     * @param  array<string, string>  $cells
     * @param  Collection<string, User>  $byEmail
     * @param  Collection<string, User>  $byNumber
     * @param  list<string>  $problems
     */
    private function person(array $cells, Collection $byEmail, Collection $byNumber, array &$problems): ?User
    {
        $email = strtolower($cells['email'] ?? '');
        $number = strtolower($cells['employee_no'] ?? '');

        if ($email === '' && $number === '') {
            $problems[] = 'Give the person\'s email or employee number.';

            return null;
        }

        $byMail = $email === '' ? null : $byEmail->get($email);
        $byNo = $number === '' ? null : $byNumber->get($number);

        if ($email !== '' && $byMail === null) {
            $problems[] = 'No '.app(Branding::class)->productName().' account with this email.';

            return null;
        }

        if ($email === '' && $byNo === null) {
            $problems[] = 'Nobody has this employee number.';

            return null;
        }

        if ($byMail !== null && $number !== '' && $byNo?->id !== $byMail->id) {
            $problems[] = 'The email and the employee number are not the same person.';
        }

        return $byMail ?? $byNo;
    }

    /**
     * The kind of leave a row names, when it is open to the person.
     *
     * @param  list<string>  $problems
     */
    private function rule(?User $person, string $key, array &$problems): ?LeaveRule
    {
        $key = strtolower(trim($key));

        if ($key === '') {
            $problems[] = 'leave_type cannot be empty.';

            return null;
        }

        if ($key === LeaveType::CompOff->value) {
            $problems[] = 'Comp off is drawn from earned credit and is not imported. Record it on HR Centre.';

            return null;
        }

        if ($person === null) {
            return null;
        }

        $open = array_filter($this->types->for($person), fn (LeaveRule $rule): bool => ! $rule->isCompOff());
        $rule = $open[$key] ?? null;

        if ($rule === null) {
            $problems[] = '"'.$key.'" is not a kind of leave open to '.$person->name.'. Use one of: '.implode(', ', array_keys($open)).'.';

            return null;
        }

        if ($rule->gender !== null && $person->employeeProfile?->gender !== $rule->gender) {
            $problems[] = $rule->label.' is for '.$rule->gender.' staff, and '.$person->name.'\'s file does not say so.';
        }

        return $rule;
    }

    /**
     * A date of the file: YYYY-MM-DD, or with slashes in the order decided for the whole file.
     *
     * @param  'dm'|'md'  $order
     * @param  list<string>  $problems
     */
    private function date(string $value, string $column, string $order, array &$problems): ?CarbonImmutable
    {
        if ($value === '') {
            $problems[] = $column.' cannot be empty.';

            return null;
        }

        if ($order === 'md' && preg_match(self::SLASH_DATE, $value, $parts) === 1) {
            $value = $parts[2].'/'.$parts[1].'/'.$parts[3];
        }

        $date = BulkUpload::date($value);

        if ($date === null) {
            $problems[] = $column.': give the date as YYYY-MM-DD or '.($order === 'md' ? 'MM/DD/YYYY' : 'DD/MM/YYYY').'.';

            return null;
        }

        return CarbonImmutable::parse($date)->startOfDay();
    }

    /**
     * Payroll runs already sent or locked, by company and month.
     *
     * @return Collection<string, HrPayrollRun>
     */
    private function sentRuns(): Collection
    {
        return HrPayrollRun::query()
            ->whereIn('status', [HrPayrollRun::SENT, HrPayrollRun::LOCKED])
            ->where('off_cycle_no', 0)
            ->get()
            ->mapWithKeys(fn (HrPayrollRun $run): array => [$run->company_id.':'.sprintf('%04d-%02d', $run->year, $run->month) => $run]);
    }

    /**
     * Who already has a carry forward, waiting or approved, into which year, as "user_id:year" keys.
     *
     * @return array<string, true>
     */
    private function carriedForward(): array
    {
        return LeaveAdjustment::query()
            ->where('kind', LeaveAdjustment::KIND_CARRY)
            ->get(['user_id', 'year'])
            ->mapWithKeys(fn (LeaveAdjustment $adjustment): array => [$adjustment->user_id.':'.$adjustment->year => true])
            ->all();
    }

    /**
     * The years of a stretch of leave whose balance was already carried into the next year for this person.
     *
     * @param  array<string, true>  $carried
     * @return list<int>
     */
    private function carriedYears(int $userId, CarbonImmutable $from, CarbonImmutable $to, array $carried): array
    {
        $years = [];

        for ($year = $from->year; $year <= $to->year; $year++) {
            if (isset($carried[$userId.':'.($year + 1)])) {
                $years[] = $year;
            }
        }

        return $years;
    }

    /**
     * Notes leave already on file, or on an earlier row of the file, that shares a day with this row.
     *
     * @param  Collection<int, Collection<int, LeaveRequest>>  $onFile
     * @param  array<int, list<array{row: int, from: string, to: string}>>  $inFile
     * @param  list<string>  $problems
     */
    private function overlaps(User $person, CarbonImmutable $from, CarbonImmutable $to, int $row, Collection $onFile, array $inFile, array &$problems): void
    {
        $clash = ($onFile->get($person->id) ?? collect())->first(
            fn (LeaveRequest $request): bool => $request->starts_on->lessThanOrEqualTo($to) && $request->ends_on->greaterThanOrEqualTo($from)
        );

        if ($clash !== null) {
            $problems[] = 'Overlaps leave already on file: '.$clash->type->label().', '.$clash->period().' ('.strtolower($clash->status->label()).').';
        }

        foreach ($inFile[$person->id] ?? [] as $earlier) {
            if ($earlier['from'] <= $to->toDateString() && $earlier['to'] >= $from->toDateString()) {
                $problems[] = 'Overlaps row '.$earlier['row'].' of this file.';

                break;
            }
        }
    }

    /**
     * The months of a half-paid or unpaid leave whose payroll run for the person's company is already sent or locked.
     *
     * @param  Collection<string, HrPayrollRun>  $sentRuns
     * @return list<string> Months in words, e.g. "March 2027".
     */
    private function paidMonthsSent(User $person, LeaveRule $rule, CarbonImmutable $from, CarbonImmutable $to, Collection $sentRuns): array
    {
        $companyId = $person->employeeProfile?->company_id;

        if ($rule->paid === 'full' || $companyId === null || $sentRuns->isEmpty()) {
            return [];
        }

        $months = [];

        for ($month = $from->startOfMonth(); $month->lessThanOrEqualTo($to); $month = $month->addMonthNoOverflow()) {
            if ($sentRuns->has($companyId.':'.$month->format('Y-m'))) {
                $months[] = $month->format('F Y');
            }
        }

        return $months;
    }

    private function reason(?string $half, ?string $note): ?string
    {
        $parts = array_filter([$half === null ? null : self::HALF_DAYS[$half], $note]);

        return $parts === [] ? null : implode('. ', $parts);
    }
}
