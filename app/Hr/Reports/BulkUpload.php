<?php

namespace App\Hr\Reports;

use App\Audit\AuditLogger;
use App\Auth\Role;
use App\Branding\Branding;
use App\Hr\EmployeeFiles;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\Org\Organisation;
use App\Hr\Org\StaffFile;
use App\Hr\OwnRecord;
use App\Models\EmployeeProfile;
use App\Models\HrCompany;
use App\Models\HrCostCentre;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Filling many employee files from one CSV file. There are three kinds of file: new joiners, changes and leavers.
 * None of them creates an account: a row is matched to an existing HRMS account by its email. A file is first
 * checked, which reports every problem by row and column and saves nothing; applying it checks it again and saves the
 * rows without problems in one go, through the same services the HR pages use, so every person's change is audited.
 * An empty cell always means "leave as it is". A row for someone outside the people the HR person looks after, or one
 * that would move a person into a company outside them, is a problem of that row and is never saved.
 */
final class BulkUpload
{
    public const MAX_ROWS = 2000;

    public const KINDS = ['joiners' => 'New joiners', 'changes' => 'Changes', 'leavers' => 'Leavers'];

    private const FILE_COLUMNS = ['email', 'employee_no', 'joined_on', 'probation_ends_on', 'company', 'grade', 'cost_centre', 'designation', 'employment_type', 'manager_email', 'date_of_birth', 'nationality', 'gender', 'marital_status'];

    /** The columns of each kind of file, in the order of its template. */
    public const COLUMNS = [
        'joiners' => self::FILE_COLUMNS,
        'changes' => self::FILE_COLUMNS,
        'leavers' => ['email', 'left_on', 'exit_type', 'exit_reason', 'rehire_eligible'],
    ];

    /** The columns a row cannot leave empty. */
    public const REQUIRED = [
        'joiners' => ['email', 'joined_on'],
        'changes' => ['email'],
        'leavers' => ['email', 'left_on', 'exit_type'],
    ];

    private const DATE_COLUMNS = ['joined_on', 'probation_ends_on', 'date_of_birth', 'left_on'];

    /** The cells that take one of a fixed list of answers, written as the stored word or as its label. */
    private const CHOICES = [
        'exit_type' => EmployeeProfile::EXIT_TYPES,
        'gender' => EmployeeProfile::GENDERS,
        'marital_status' => EmployeeProfile::MARITAL_STATUSES,
        'employment_type' => EmployeeProfile::EMPLOYMENT_TYPES,
    ];

    /** Which part of the file each plain column is saved with. */
    private const SAVED_AS = [
        'file' => ['employee_no', 'joined_on', 'probation_ends_on', 'left_on', 'exit_type', 'exit_reason'],
        'personal' => ['date_of_birth', 'nationality', 'gender', 'marital_status'],
        'place' => ['designation', 'employment_type'],
    ];

    private const MAX_LENGTHS = ['employee_no' => 20, 'designation' => 120, 'nationality' => 60, 'exit_reason' => 200];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly EmployeeFiles $files,
        private readonly StaffFile $staffFile,
        private readonly Organisation $organisation,
        private readonly OwnRecord $ownRecord,
        private readonly HrAccess $access,
    ) {}

    /** The empty file HR fills in: one line of column names, readable by Excel. */
    public function template(string $kind): string
    {
        return "\u{FEFF}".implode(',', self::COLUMNS[$kind])."\r\n";
    }

    /**
     * Reads the text of an uploaded CSV file into rows. Commas and semicolons both work as the separator, and column
     * names may be written with spaces or capitals.
     *
     * @return list<array{row: int, cells: array<string, string>}> The row number is the line in the file, counting the heading as 1.
     *
     * @throws LeaveDenied when the file cannot be used at all
     */
    public function read(string $kind, string $contents): array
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
        $unknown = array_values(array_diff(array_filter($columns, fn (string $name): bool => $name !== ''), self::COLUMNS[$kind]));
        $missing = array_values(array_diff(self::REQUIRED[$kind], $columns));

        if ($unknown !== [] || $missing !== []) {
            fclose($stream);

            throw new LeaveDenied(
                ($missing !== [] ? 'The file has no column called '.implode(' or ', $missing).'. ' : 'The file has a column this upload does not use: '.implode(', ', $unknown).'. ')
                .'Use the '.strtolower(self::KINDS[$kind]).' template without renaming its columns.'
            );
        }

        $rows = [];
        $line = 1;

        while (($cells = fgetcsv($stream, null, $separator, '"', '')) !== false) {
            $line++;
            $named = [];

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
     * Checks every row and saves nothing.
     *
     * @param  list<array{row: int, cells: array<string, string>}>  $rows
     * @return array{errors: list<array{row: int, column: string, problem: string}>, changes: list<array{row: int, user_id: int, name: string, columns: list<string>, file: array<string, mixed>, personal: array<string, mixed>, place: array<string, mixed>, manager_id: int|null}>, unchanged: int, total: int, with_errors: int}
     */
    public function check(string $kind, array $rows, User $actor): array
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);

        $lookups = $this->lookups($rows);
        $errors = [];
        $changes = [];
        $unchanged = 0;
        $withErrors = 0;
        $seenEmails = [];
        $seenNumbers = [];

        foreach ($rows as $row) {
            $problems = [];
            $cells = $row['cells'];
            $email = strtolower($cells['email'] ?? '');
            $person = $lookups['people']->get($email);

            foreach (self::REQUIRED[$kind] as $column) {
                if (($cells[$column] ?? '') === '') {
                    $problems[$column] = 'This cannot be empty.';
                }
            }

            if ($person !== null && ! $this->ownRecord->mayKeep($actor, $person)) {
                $problems['email'] = 'You cannot change your own staff file by upload. Ask for the change on My file: your manager approves it.';
            } elseif ($person !== null && ! $this->access->managesPerson($actor, $person)) {
                $person = null;
            }

            if ($email !== '' && $person === null) {
                $problems['email'] = 'No '.app(Branding::class)->productName().' account with this email';
            } elseif ($email !== '' && isset($seenEmails[$email])) {
                $problems['email'] = 'This email is also on row '.$seenEmails[$email].'. Keep one row for each person.';
            }

            $seenEmails[$email] ??= $row['row'];
            $resolved = $this->resolve($kind, $cells, $person, $lookups, $problems);

            if (isset($resolved['place']['company_id']) && ! $this->access->managesCompany($actor, $resolved['place']['company_id'])) {
                $problems['company'] = 'This company is outside the people you look after.';
            }

            $number = $resolved['file']['employee_no'] ?? null;

            if ($number !== null && ! isset($problems['employee_no'])) {
                $holder = $lookups['numbers'][strtolower($number)] ?? null;

                if (($holder !== null && $holder !== $person?->id) || isset($seenNumbers[strtolower($number)])) {
                    $problems['employee_no'] = 'Someone else already has this employee number.';
                }

                $seenNumbers[strtolower($number)] = true;
            }

            if ($problems !== []) {
                $withErrors++;

                foreach ($problems as $column => $problem) {
                    $errors[] = ['row' => $row['row'], 'column' => $column, 'problem' => $problem];
                }

                continue;
            }

            $columns = $this->differences($person, $resolved);

            if ($columns === []) {
                $unchanged++;

                continue;
            }

            $changes[] = ['row' => $row['row'], 'user_id' => $person->id, 'name' => $person->name, 'columns' => $columns, ...$resolved];
        }

        return ['errors' => $errors, 'changes' => $changes, 'unchanged' => $unchanged, 'total' => count($rows), 'with_errors' => $withErrors];
    }

    /**
     * Checks the rows again and saves the ones without problems, all of them or none. Rows with a problem are left
     * out and reported; rows that would change nothing are skipped.
     *
     * @param  list<array{row: int, cells: array<string, string>}>  $rows
     * @return array{errors: list<array{row: int, column: string, problem: string}>, saved: int, unchanged: int, total: int, with_errors: int}
     *
     * @throws LeaveDenied when a row is refused while saving; nothing is saved then
     */
    public function apply(string $kind, array $rows, User $actor): array
    {
        $checked = $this->check($kind, $rows, $actor);
        $people = User::query()->whereIn('id', array_column($checked['changes'], 'user_id'))->get()->keyBy('id');

        DB::transaction(function () use ($checked, $people, $actor): void {
            foreach ($checked['changes'] as $change) {
                $person = $people->get($change['user_id']);

                try {
                    if ($change['file'] !== []) {
                        $this->files->save($person, $change['file'], array_keys($change['file']), $actor);
                    }

                    if ($change['personal'] !== []) {
                        $this->staffFile->savePersonal($person, $change['personal'], $actor);
                    }

                    if ($change['place'] !== []) {
                        $this->organisation->place($person, $change['place'], $actor);
                    }
                } catch (LeaveDenied $denied) {
                    throw new LeaveDenied('Row '.$change['row'].': '.$denied->getMessage().' Nothing was saved.');
                }

                if ($change['manager_id'] !== null && (int) $person->reports_to_id !== $change['manager_id']) {
                    $before = $person->reports_to_id === null ? null : (int) $person->reports_to_id;
                    $person->forceFill(['reports_to_id' => $change['manager_id']])->save();
                    $this->audit->record('hr_reports_to_changed', $actor, 'user', $person->id, ['reports_to_id' => $before], ['reports_to_id' => $change['manager_id']]);
                }
            }
        });

        $this->audit->record('hr_bulk_upload_applied', $actor, 'employee_bulk_upload', null, null, null, [
            'kind' => $kind,
            'rows' => $checked['total'],
            'saved' => count($checked['changes']),
            'unchanged' => $checked['unchanged'],
            'with_errors' => $checked['with_errors'],
            'user_ids' => array_column($checked['changes'], 'user_id'),
        ]);

        return [
            'errors' => $checked['errors'],
            'saved' => count($checked['changes']),
            'unchanged' => $checked['unchanged'],
            'total' => $checked['total'],
            'with_errors' => $checked['with_errors'],
        ];
    }

    /**
     * Reads a date written as YYYY-MM-DD or DD/MM/YYYY.
     *
     * @return string|null The date as YYYY-MM-DD, or null when it is not a real date in one of the two forms.
     */
    public static function date(string $value): ?string
    {
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $value, $parts) === 1) {
            [$year, $month, $day] = [(int) $parts[1], (int) $parts[2], (int) $parts[3]];
        } elseif (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $value, $parts) === 1) {
            [$year, $month, $day] = [(int) $parts[3], (int) $parts[2], (int) $parts[1]];
        } else {
            return null;
        }

        return checkdate($month, $day, $year) && $year >= 1900 ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
    }

    /**
     * Everything the rows are matched against, read once: only the accounts and employee numbers the rows name, a
     * chunk of emails at a time, never the whole staff list.
     *
     * @param  list<array{row: int, cells: array<string, string>}>  $rows
     * @return array{people: Collection<string, User>, numbers: array<string, int>, companies: Collection<int, HrCompany>, grades: array<string, int>, cost_centres: Collection<int, HrCostCentre>}
     */
    private function lookups(array $rows): array
    {
        $emails = [];
        $wantedNumbers = [];

        foreach ($rows as $row) {
            foreach (['email', 'manager_email'] as $column) {
                if (($row['cells'][$column] ?? '') !== '') {
                    $emails[strtolower($row['cells'][$column])] = true;
                }
            }

            if (($row['cells']['employee_no'] ?? '') !== '') {
                $wantedNumbers[strtolower($row['cells']['employee_no'])] = true;
            }
        }

        $people = collect();

        foreach (array_chunk(array_keys($emails), 500) as $chunk) {
            $people = $people->concat(User::query()
                ->where(fn ($users) => $users->whereNull('role')->orWhere('role', '!=', Role::MachineService->value))
                ->whereIn(DB::raw('lower(email)'), $chunk)
                ->with('employeeProfile')
                ->get());
        }

        $numbers = [];

        foreach (array_chunk(array_keys($wantedNumbers), 500) as $chunk) {
            EmployeeProfile::query()->whereIn(DB::raw('lower(employee_no)'), $chunk)->get(['user_id', 'employee_no'])
                ->each(function (EmployeeProfile $profile) use (&$numbers): void {
                    $numbers[strtolower((string) $profile->employee_no)] = $profile->user_id;
                });
        }

        return [
            'people' => $people->keyBy(fn (User $person): string => strtolower($person->email)),
            'numbers' => $numbers,
            'companies' => $this->organisation->companies(),
            'grades' => $this->organisation->grades()->mapWithKeys(fn ($grade): array => [strtoupper($grade->code) => $grade->id])->all(),
            'cost_centres' => $this->organisation->costCentres(),
        ];
    }

    /**
     * Turns a row's cells into what would be saved, noting each cell that cannot be used.
     *
     * @param  array<string, string>  $cells
     * @param  array<string, mixed>  $lookups
     * @param  array<string, string>  $problems  By column; added to.
     * @return array{file: array<string, mixed>, personal: array<string, mixed>, place: array<string, mixed>, manager_id: int|null}
     */
    private function resolve(string $kind, array $cells, ?User $person, array $lookups, array &$problems): array
    {
        $given = array_filter($cells, fn (string $value): bool => $value !== '');
        $file = [];
        $personal = [];
        $place = [];
        $managerId = null;

        foreach (self::MAX_LENGTHS as $column => $length) {
            if (isset($given[$column]) && mb_strlen($given[$column]) > $length) {
                $problems[$column] = 'This is longer than '.$length.' characters.';
            }
        }

        foreach (self::DATE_COLUMNS as $column) {
            if (isset($given[$column])) {
                $date = self::date($given[$column]);

                if ($date === null) {
                    $problems[$column] = 'Give the date as YYYY-MM-DD or DD/MM/YYYY.';
                } else {
                    $given[$column] = $date;
                }
            }
        }

        foreach (self::CHOICES as $column => $choices) {
            if (isset($given[$column])) {
                $key = $this->choice($given[$column], $choices);

                if ($key === null) {
                    $problems[$column] = 'Use one of: '.implode(', ', $choices).'.';
                } else {
                    $given[$column] = $key;
                }
            }
        }

        foreach (self::SAVED_AS as $group => $columns) {
            foreach ($columns as $column) {
                if (isset($given[$column]) && ! isset($problems[$column])) {
                    ${$group}[$column] = $given[$column];
                }
            }
        }

        if (isset($given['rehire_eligible'])) {
            $answer = strtolower($given['rehire_eligible']);

            if (in_array($answer, ['yes', 'y', 'true', '1', 'no', 'n', 'false', '0'], true)) {
                $file['rehire_eligible'] = in_array($answer, ['yes', 'y', 'true', '1'], true);
            } else {
                $problems['rehire_eligible'] = 'Write yes or no.';
            }
        }

        $current = $person?->employeeProfile;
        $joined = $file['joined_on'] ?? $current?->joined_on?->toDateString();

        if (isset($file['probation_ends_on'], $joined) && ! isset($problems['probation_ends_on']) && $file['probation_ends_on'] < $joined) {
            $problems['probation_ends_on'] = 'The probation cannot end before the joining date.';
        }

        if (isset($file['left_on'], $joined) && ! isset($problems['left_on']) && $file['left_on'] < $joined) {
            $problems['left_on'] = 'The last working day cannot be before the joining date ('.$joined.').';
        }

        if (isset($personal['date_of_birth']) && ! isset($problems['date_of_birth']) && $personal['date_of_birth'] >= LeaveDesk::today()->toDateString()) {
            $problems['date_of_birth'] = 'A date of birth is in the past.';
        }

        $companyId = $current?->company_id;

        if (isset($given['company'])) {
            $matches = $lookups['companies']->filter(fn (HrCompany $company): bool => strcasecmp($company->name, $given['company']) === 0);

            if ($matches->count() !== 1) {
                $problems['company'] = $matches->isEmpty() ? 'No company or branch with this name.' : 'More than one company or branch has this name.';
            } elseif ($matches->first()->id !== $companyId && (! $matches->first()->isConfirmed() || ! $matches->first()->is_active)) {
                $problems['company'] = 'This company is a draft or not active. Confirm it on Organisation first.';
            } else {
                $companyId = $place['company_id'] = $matches->first()->id;
            }
        }

        if (isset($given['grade'])) {
            $gradeId = $lookups['grades'][strtoupper($given['grade'])] ?? null;

            if ($gradeId === null) {
                $problems['grade'] = 'No grade with this code.';
            } else {
                $place['grade_id'] = $gradeId;
            }
        }

        if (isset($given['cost_centre'])) {
            $costCentre = $this->costCentre($lookups['cost_centres'], $given['cost_centre'], $companyId);

            if ($costCentre === null) {
                $problems['cost_centre'] = 'No cost centre with this code for the person\'s company.';
            } else {
                $place['cost_centre_id'] = $costCentre->id;
            }
        }

        if (isset($given['manager_email'])) {
            $manager = $lookups['people']->get(strtolower($given['manager_email']));
            $problem = match (true) {
                $manager === null => 'No '.app(Branding::class)->productName().' account with this email',
                ! $manager->is_active => 'This account is disabled, so nobody can report to it.',
                $person !== null && $manager->id === $person->id => 'A person cannot be their own manager.',
                $person !== null && $this->reportsUpTo($manager, $person, $lookups['people']) => $manager->name.' already reports to '.$person->name.'.',
                default => null,
            };

            if ($problem === null) {
                $managerId = $manager->id;
            } else {
                $problems['manager_email'] = $problem;
            }
        }

        if ($kind === 'changes' && $problems === [] && $file === [] && $personal === [] && $place === [] && $managerId === null) {
            $problems['email'] = 'Every other cell in this row is empty, so there is nothing to change.';
        }

        return ['file' => $file, 'personal' => $personal, 'place' => $place, 'manager_id' => $managerId];
    }

    /**
     * The columns of a row whose value differs from what is on the person's file now.
     *
     * @param  array{file: array<string, mixed>, personal: array<string, mixed>, place: array<string, mixed>, manager_id: int|null}  $resolved
     * @return list<string>
     */
    private function differences(User $person, array $resolved): array
    {
        $current = $person->employeeProfile;
        $columns = [];

        foreach ([...$resolved['file'], ...$resolved['personal'], ...$resolved['place']] as $field => $value) {
            $now = $current?->{$field};
            $now = $now instanceof \DateTimeInterface ? $now->format('Y-m-d') : $now;
            $now = $field === 'employment_type' ? ($now ?? 'employee') : $now;

            if ($now === null || $this->plain($now) !== $this->plain($value)) {
                $columns[] = (string) preg_replace('/_id$/', '', $field);
            }
        }

        if ($resolved['manager_id'] !== null && (int) $person->reports_to_id !== $resolved['manager_id']) {
            $columns[] = 'manager_email';
        }

        return $columns;
    }

    private function plain(mixed $value): string
    {
        return is_bool($value) ? (string) (int) $value : (string) $value;
    }

    /**
     * @param  array<string, string>  $choices  Stored key to label.
     * @return string|null The stored key for what was typed: either the key or its label, in any case.
     */
    private function choice(string $typed, array $choices): ?string
    {
        foreach ($choices as $key => $label) {
            if (strcasecmp($typed, $key) === 0 || strcasecmp($typed, $label) === 0 || strcasecmp(str_replace(' ', '_', $typed), $key) === 0) {
                return $key;
            }
        }

        return null;
    }

    /**
     * The cost centre a code means for someone in a company: that company's own, else one shared by the whole group,
     * else the only one with that code.
     *
     * @param  Collection<int, HrCostCentre>  $costCentres
     */
    private function costCentre(Collection $costCentres, string $code, ?int $companyId): ?HrCostCentre
    {
        $withCode = $costCentres->filter(fn (HrCostCentre $costCentre): bool => strcasecmp($costCentre->code, $code) === 0);

        return ($companyId === null ? null : $withCode->firstWhere('company_id', $companyId))
            ?? $withCode->firstWhere('company_id', null)
            ?? ($withCode->count() === 1 ? $withCode->first() : null);
    }

    /**
     * Whether the manager already answers, directly or through others, to the person.
     *
     * @param  Collection<string, User>  $people
     */
    private function reportsUpTo(User $manager, User $person, Collection $people): bool
    {
        $byId = $people->keyBy('id');
        $seen = [];
        $current = $manager;

        while ($current !== null && $current->reports_to_id !== null && ! isset($seen[$current->id])) {
            $seen[$current->id] = true;

            if ((int) $current->reports_to_id === $person->id) {
                return true;
            }

            $current = $byId->get((int) $current->reports_to_id) ?? User::query()->find((int) $current->reports_to_id, ['id', 'reports_to_id']);
        }

        return false;
    }
}
