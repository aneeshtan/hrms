<?php

namespace App\Hr\Performance;

use App\Audit\AuditLogger;
use App\Auth\Role;
use App\Branding\Branding;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Models\HrRating;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Loading earlier years' ratings from a CSV file of email, year and rating, in the style of the employee bulk upload:
 * the file is first checked, reporting every problem by row and column and saving nothing; applying it checks again
 * and saves the good rows in one go. A rating already written by an appraisal is never replaced by an import, and a
 * row about someone outside the people the HR person looks after reads exactly like an email nobody has.
 */
final class RatingImport
{
    public const COLUMNS = ['email', 'year', 'rating'];

    public const MAX_ROWS = 2000;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly HrAccess $access,
    ) {}

    public function template(): string
    {
        return "\u{FEFF}".implode(',', self::COLUMNS)."\r\n";
    }

    /**
     * Reads the text of an uploaded CSV file into rows. Commas and semicolons both work as the separator.
     *
     * @return list<array{row: int, cells: array<string, string>}>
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
        $missing = array_values(array_diff(self::COLUMNS, $columns));

        if ($missing !== []) {
            fclose($stream);

            throw new LeaveDenied('The file has no column called '.implode(' or ', $missing).'. Use the template without renaming its columns.');
        }

        $rows = [];
        $line = 1;

        while (($cells = fgetcsv($stream, null, $separator, '"', '')) !== false) {
            $line++;
            $named = [];

            foreach ($columns as $index => $column) {
                if (in_array($column, self::COLUMNS, true)) {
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
     * @return array{errors: list<array{row: int, column: string, problem: string}>, ratings: list<array{row: int, user_id: int, name: string, year: int, rating: float, replaces: float|null}>, total: int}
     */
    public function check(array $rows, User $actor): array
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);

        $scope = $this->access->managed($actor);
        $people = $scope->constrainUsers(User::query())
            ->where(fn ($users) => $users->whereNull('role')->orWhere('role', '!=', Role::MachineService->value))
            ->with('employeeProfile:id,user_id,company_id')
            ->get(['id', 'name', 'email'])
            ->keyBy(fn (User $person): string => strtolower($person->email));
        $existing = HrRating::query()->get(['user_id', 'year', 'rating', 'source'])->keyBy(fn (HrRating $rating): string => $rating->user_id.':'.$rating->year);
        $thisYear = LeaveDesk::today()->year;
        $errors = [];
        $ratings = [];
        $seen = [];

        foreach ($rows as $row) {
            $cells = $row['cells'];
            $problems = [];
            $person = $people->get(strtolower($cells['email'] ?? ''));
            $year = $cells['year'] ?? '';
            $rating = str_replace(',', '.', $cells['rating'] ?? '');

            if (($cells['email'] ?? '') === '') {
                $problems['email'] = 'This cannot be empty.';
            } elseif ($person === null) {
                $problems['email'] = 'No '.app(Branding::class)->productName().' account with this email';
            } elseif ($person->id === $actor->id) {
                $problems['email'] = 'You cannot load your own rating. Ask another HR holder.';
            }

            if (preg_match('/^\d{4}$/', $year) !== 1 || (int) $year < 2000 || (int) $year > $thisYear) {
                $problems['year'] = 'Give a year from 2000 to '.$thisYear.'.';
            }

            if (! is_numeric($rating) || (float) $rating < 1 || (float) $rating > 5) {
                $problems['rating'] = 'Give a rating from 1 to 5. More than one decimal is rounded to one.';
            }

            if ($problems === []) {
                $key = $person->id.':'.(int) $year;
                $current = $existing->get($key);

                if (isset($seen[$key])) {
                    $problems['email'] = 'This person and year are also on row '.$seen[$key].'. Keep one row for each.';
                } elseif ($current !== null && $current->source === HrRating::APPRAISAL) {
                    $problems['year'] = 'This year\'s rating came from an appraisal and is not replaced by an import.';
                }

                $seen[$key] ??= $row['row'];
            }

            if ($problems !== []) {
                foreach ($problems as $column => $problem) {
                    $errors[] = ['row' => $row['row'], 'column' => $column, 'problem' => $problem];
                }

                continue;
            }

            $ratings[] = [
                'row' => $row['row'],
                'user_id' => $person->id,
                'name' => $person->name,
                'year' => (int) $year,
                'rating' => Scoring::roundHalfUp($rating, 1),
                'replaces' => $existing->get($person->id.':'.(int) $year)?->rating,
            ];
        }

        return ['errors' => $errors, 'ratings' => $ratings, 'total' => count($rows)];
    }

    /**
     * Checks the rows again and saves the good ones in one go.
     *
     * @param  list<array{row: int, cells: array<string, string>}>  $rows
     * @return array{errors: list<array{row: int, column: string, problem: string}>, saved: int, total: int}
     */
    public function apply(array $rows, User $actor): array
    {
        $checked = $this->check($rows, $actor);

        DB::transaction(function () use ($checked): void {
            foreach ($checked['ratings'] as $rating) {
                HrRating::query()->updateOrCreate(
                    ['user_id' => $rating['user_id'], 'year' => $rating['year']],
                    ['rating' => $rating['rating'], 'source' => HrRating::IMPORTED, 'appraisal_id' => null],
                );
            }
        });

        $this->audit->record('hr_ratings_imported', $actor, 'hr_rating', null, null, null, [
            'rows' => $checked['total'],
            'saved' => count($checked['ratings']),
            'with_errors' => count(array_unique(array_column($checked['errors'], 'row'))),
            'user_ids' => array_column($checked['ratings'], 'user_id'),
        ]);

        return ['errors' => $checked['errors'], 'saved' => count($checked['ratings']), 'total' => $checked['total']];
    }
}
