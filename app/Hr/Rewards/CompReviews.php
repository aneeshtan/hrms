<?php

namespace App\Hr\Rewards;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\Movements\Movements;
use App\Hr\Org\Pay;
use App\Hr\Payroll\PayAccess;
use App\Models\EmployeeMovement;
use App\Models\EmployeePay;
use App\Models\HrCompReview;
use App\Models\HrCompReviewLine;
use App\Models\HrGrade;
use App\Models\User;
use App\Notifications\HrNotice;
use App\Team\Departments;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The yearly compensation review. HR opens it for a year with its rules: inflation for everyone (or by country), a
 * merit matrix of rating band by compa-ratio band, a promotion increase, and a budget as a share of payroll. Each
 * person on staff with pay gets a line: inflation + merit + any market correction + promotion, plus what their
 * manager adds or takes off within the guideline, plus HR's calibration, applied to gross or basic pay. Someone
 * other than the person who last prepared it finalises it; each line then becomes a pay change in Movements.
 *
 * Whoever in HR changes the substance of an open review (its rules, a calibration, an uploaded file) becomes its
 * preparer, so they cannot finalise it. A manager's adjustment within the guideline does not: it is a bounded input
 * from outside HR on rules HR set, and the finaliser still sees it before anything is applied.
 */
final class CompReviews
{
    /** The columns of the review file HR downloads and uploads again. Only the editable ones are read back. */
    public const COLUMNS = ['email', 'name', 'currency', 'current_gross', 'rating', 'compa_ratio', 'inflation_pct', 'merit_pct', 'correction_pct', 'promoted', 'new_grade', 'promotion_pct', 'manager_adjust_pct', 'hr_adjust_pct', 'hr_reason', 'total_pct', 'increase', 'new_gross'];

    public const EDITABLE = ['rating', 'correction_pct', 'promoted', 'new_grade', 'hr_adjust_pct', 'hr_reason'];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly HrAccess $access,
        private readonly SecondPerson $second,
        private readonly PayPosition $position,
        private readonly RatingSource $ratings,
        private readonly PayAccess $payAccess,
    ) {}

    /**
     * Opens a review with a line for everyone on staff who has pay, and tells each manager in the bell. Given a
     * company, the review is for the people of that company and its branches; without one it is for the whole group,
     * which only HR for the whole group opens. Lines are built two hundred people at a time.
     *
     * @param  array<string, mixed>  $input
     */
    public function open(array $input, User $actor): HrCompReview
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $companyId = empty($input['company_id']) ? null : (int) $input['company_id'];
        $this->payAccess->authorizeRunFor($actor, $companyId);

        $review = DB::transaction(function () use ($input, $actor, $companyId): HrCompReview {
            $review = HrCompReview::query()->create([...$this->rules($input), 'company_id' => $companyId, 'year' => (int) $input['year'], 'status' => HrCompReview::OPEN, 'prepared_by' => $actor->id]);
            $resolve = $this->position->resolver();

            Departments::staff(User::query())
                ->when($companyId !== null, fn ($query) => $query->whereHas('employeeProfile', fn ($profile) => $profile->whereIn('company_id', PayAccess::withBranches($companyId))))
                ->with(['employeeProfile.company', 'employeeProfile.grade'])
                ->chunkById(200, function (Collection $people) use ($review, $resolve): void {
                    $this->openLines($review, $people, $resolve);
                });

            return $review;
        });

        $this->audit->record('hr_comp_review_opened', $actor, 'hr_comp_review', $review->id, null, ['year' => $review->year, 'company_id' => $review->company_id, 'lines' => $review->lines()->count()]);
        $this->tellManagers($review, $actor);

        return $review;
    }

    /**
     * Refuses unless the person holds Manage HR and works with the pay of everyone the review is for.
     *
     * @throws AuthorizationException
     */
    public function authorizeReview(HrCompReview $review, User $actor): void
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->payAccess->authorizeRunFor($actor, $review->company_id === null ? null : (int) $review->company_id);
    }

    /**
     * The reviews the person works with, newest first.
     *
     * @return Collection<int, HrCompReview>
     */
    public function reviewsFor(User $actor): Collection
    {
        return $this->payAccess->scope($actor)->constrainByCompany(HrCompReview::query())
            ->withCount('lines')
            ->with(['preparer:id,name', 'finaliser:id,name'])
            ->orderByDesc('year')
            ->orderByDesc('id')
            ->get()
            ->filter(fn (HrCompReview $review): bool => $this->payAccess->coversRunFor($actor, $review->company_id === null ? null : (int) $review->company_id))
            ->values();
    }

    /**
     * The lines of one chunk of people.
     *
     * @param  Collection<int, User>  $people
     * @param  callable(User, EmployeePay|null): array<string, mixed>  $resolve
     */
    private function openLines(HrCompReview $review, Collection $people, callable $resolve): void
    {
        $pays = $this->position->currentPays($people);
        $promotions = $this->promotions($review, $people);

        foreach ($people as $person) {
            $pay = $pays->get($person->id);

            if ($pay === null) {
                continue;
            }

            $position = $resolve($person, $pay);
            $line = new HrCompReviewLine([
                'comp_review_id' => $review->id,
                'user_id' => $person->id,
                'manager_id' => $person->reports_to_id,
                'country' => $person->employeeProfile?->company?->country,
                'currency' => $pay->currency,
                'current_pay' => json_encode($this->partsOf($pay)),
                'rating' => $this->ratings->for($person, $review->year),
                'compa_ratio' => $position['compa_ratio'],
                'promoted' => isset($promotions[$person->id]),
                'new_grade_id' => $promotions[$person->id] ?? null,
            ]);
            $this->work($line, $review);
        }
    }

    /**
     * Changes the rules of an open review and works every line out again. Corrections, ratings and adjustments stay.
     *
     * @param  array<string, mixed>  $input
     */
    public function updateRules(HrCompReview $review, array $input, User $actor): HrCompReview
    {
        $this->assertOpen($review, $actor);

        DB::transaction(function () use ($review, $input, $actor): void {
            $review->update([...$this->rules($input), 'prepared_by' => $actor->id]);

            foreach ($review->lines()->get() as $line) {
                $this->work($line, $review);
            }
        });

        $this->audit->record('hr_comp_review_rules_changed', $actor, 'hr_comp_review', $review->id, null, ['inflation_pct' => $review->inflation_pct, 'basis' => $review->basis, 'budget_pct' => $review->budget_pct]);

        return $review;
    }

    /** Whether this person may adjust the line as its manager: they manage the person now and it is not their own. */
    public function isManagerOf(User $actor, HrCompReviewLine $line): bool
    {
        $person = $line->relationLoaded('user') ? $line->user : $line->user()->first();

        return $person !== null && $person->id !== $actor->id && $person->reports_to_id === $actor->id;
    }

    /**
     * The manager's adjustment, within the review's guideline either way, with a reason when it is not zero.
     */
    public function adjustAsManager(HrCompReviewLine $line, float $points, ?string $reason, User $actor): HrCompReviewLine
    {
        $review = $line->review()->firstOrFail();

        if (! $this->isManagerOf($actor, $line)) {
            throw new AuthorizationException('Only the person\'s manager adjusts their proposal.');
        }

        if (! $review->isOpen()) {
            throw new LeaveDenied('The review is finalised, so proposals no longer change.');
        }

        $limit = (float) $review->manager_points;

        if (abs($points) > $limit + 0.0001) {
            throw new LeaveDenied('Stay within '.$this->points($limit).' either way of the proposal. Ask HR for more.');
        }

        if (abs($points) > 0.0001 && trim((string) $reason) === '') {
            throw new LeaveDenied('Say why you change the proposal.');
        }

        $line->manager_adjust_pct = number_format($points, 2, '.', '');
        $line->manager_reason = abs($points) > 0.0001 ? trim((string) $reason) : null;
        $this->work($line, $review);

        $this->audit->record('hr_comp_review_manager_adjusted', $actor, 'hr_comp_review', $review->id, null, ['user_id' => $line->user_id, 'points' => (float) $line->manager_adjust_pct]);

        return $line;
    }

    /**
     * HR calibrates a line: rating, market correction, promotion and its own adjustment. Never on their own line.
     *
     * @param  array{rating?: float|string|null, correction_pct?: float|string|null, promoted?: bool|null, new_grade_id?: int|null, hr_adjust_pct?: float|string|null, hr_reason?: string|null}  $input
     */
    public function calibrate(HrCompReviewLine $line, array $input, User $actor, bool $audit = true): HrCompReviewLine
    {
        $review = $line->review()->firstOrFail();
        $this->assertOpen($review, $actor);

        if ($line->user_id === $actor->id) {
            throw new LeaveDenied('Someone else in HR, or an administrator, calibrates your own line.');
        }

        if (array_key_exists('rating', $input)) {
            $line->rating = $input['rating'] === null || $input['rating'] === '' ? null : number_format(max(0, min(5, (float) $input['rating'])), 1, '.', '');
        }

        if (array_key_exists('correction_pct', $input)) {
            $line->correction_pct = number_format((float) ($input['correction_pct'] ?? 0), 2, '.', '');
        }

        if (array_key_exists('promoted', $input)) {
            $line->promoted = (bool) $input['promoted'];
            $line->new_grade_id = $line->promoted ? ($input['new_grade_id'] ?? $line->new_grade_id) : null;
        }

        if (array_key_exists('hr_adjust_pct', $input)) {
            $line->hr_adjust_pct = number_format((float) ($input['hr_adjust_pct'] ?? 0), 2, '.', '');
        }

        if (array_key_exists('hr_reason', $input)) {
            $line->hr_reason = trim((string) $input['hr_reason']) === '' ? null : trim((string) $input['hr_reason']);
        }

        if (abs((float) $line->hr_adjust_pct) > 0.0001 && $line->hr_reason === null) {
            throw new LeaveDenied('Say why HR adjusts '.$line->user?->name.'\'s proposal.');
        }

        $this->work($line, $review);

        if ($review->prepared_by !== $actor->id) {
            $review->update(['prepared_by' => $actor->id]);
        }

        if ($audit) {
            $this->audit->record('hr_comp_review_calibrated', $actor, 'hr_comp_review', $review->id, null, ['user_id' => $line->user_id, 'promoted' => $line->promoted]);
        }

        return $line;
    }

    /**
     * Finalises the review. Each line with an increase or a promotion becomes a pay change in Movements, prepared in
     * the name of the person who last prepared the review and approved by the finaliser, effective on the review's
     * date. A line about either of them is left waiting in Movements for a third person. A line whose pay in force on
     * the review's date is no longer the pay it was worked out on is left out and listed, so finalising never undoes
     * a pay change made since the review opened. The review row is locked while it is finalised, so two clicks cannot
     * raise the pay changes twice.
     *
     * @return array{changed: int, waiting: list<string>, skipped: list<string>}
     */
    public function finalise(HrCompReview $review, User $actor): array
    {
        $this->assertOpen($review, $actor);
        $this->second->assertMayApprove($review->prepared_by, $actor, 'this review', ...$this->subject($review));

        $result = ['changed' => 0, 'waiting' => [], 'skipped' => []];
        $preparer = null;

        DB::transaction(function () use ($review, $actor, &$preparer, &$result): void {
            $locked = HrCompReview::query()->whereKey($review->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isOpen()) {
                throw new LeaveDenied('This review is already finalised.');
            }

            $this->second->assertMayApprove($locked->prepared_by, $actor, 'this review', ...$this->subject($review));
            $review->setRawAttributes($locked->getAttributes(), true);
            $preparer = $review->preparer()->first();
            $pay = app(Pay::class);
            $lines = $review->lines()->with('user')->get();

            foreach ($lines as $line) {
                if (abs($line->totalPct()) < 0.0001 && ! $line->promoted) {
                    continue;
                }

                $person = $line->user;

                if ($this->payChangedSince($line, $pay->current($person, $review->effective_on))) {
                    $result['skipped'][] = $person->name.': pay changed since the review opened, so this line is left out. Work the increase out again on the new pay in Movements.';

                    continue;
                }

                try {
                    $outcome = $this->changePay($review, $line, $person, $preparer, $actor);
                } catch (LeaveDenied|AuthorizationException $refused) {
                    $result['skipped'][] = $person->name.': '.$refused->getMessage();

                    continue;
                }

                $outcome === 'waiting' ? $result['waiting'][] = $person->name : $result['changed']++;
            }

            $review->update(['status' => HrCompReview::FINALISED, 'finalised_by' => $actor->id, 'finalised_at' => now()]);
        });

        $this->audit->record('hr_comp_review_finalised', $actor, 'hr_comp_review', $review->id, null, ['year' => $review->year, 'changed' => $result['changed'], 'waiting' => count($result['waiting']), 'skipped' => count($result['skipped'])]);

        if ($preparer !== null && $preparer->id !== $actor->id) {
            $preparer->notify(new HrNotice(HrNotice::REWARDS_APPROVAL, $review->name.' is finalised', 'Finalised by '.$actor->name.'. The pay changes are in Movements.', route('hr.rewards.reviews.show', $review)));
        }

        return $result;
    }

    /**
     * Spend against the budget pool, by currency: the pool is the review's share of the monthly payroll in it.
     *
     * @param  Collection<int, HrCompReviewLine>  $lines
     * @return array<string, array{payroll: float, pool: float, spend: float, people: int}>
     */
    public function budget(HrCompReview $review, Collection $lines): array
    {
        $budget = [];

        foreach ($lines as $line) {
            $currency = $line->currency;
            $budget[$currency] ??= ['payroll' => 0.0, 'pool' => 0.0, 'spend' => 0.0, 'people' => 0];
            $budget[$currency]['payroll'] += $line->gross();
            $budget[$currency]['spend'] += (float) $line->increase_amount;
            $budget[$currency]['people']++;
        }

        foreach ($budget as $currency => $figures) {
            $budget[$currency]['payroll'] = round($figures['payroll'], 2);
            $budget[$currency]['spend'] = round($figures['spend'], 2);
            $budget[$currency]['pool'] = round($figures['payroll'] * (float) $review->budget_pct / 100, 2);
        }

        ksort($budget);

        return $budget;
    }

    /**
     * Notes in the audit log, once for the page, that someone opened a list of people's pay.
     */
    public function noteListViewed(HrCompReview $review, User $actor, string $scope, int $count): void
    {
        $this->audit->record(Pay::VIEWED, $actor, 'hr_comp_review', $review->id, null, null, ['shown' => ['pay'], 'scope' => $scope, 'count' => $count]);
    }

    /**
     * The review as a CSV file, one row per person.
     *
     * @param  Collection<int, HrCompReviewLine>  $lines
     */
    public function csv(Collection $lines): string
    {
        return CsvSheet::write(self::COLUMNS, $lines->map(fn (HrCompReviewLine $line): array => [
            $line->user?->email, $line->user?->name, $line->currency, number_format($line->gross(), 2, '.', ''),
            $line->rating, $line->compa_ratio, $line->inflation_pct, $line->merit_pct, $line->correction_pct,
            $line->promoted ? 'yes' : 'no', $line->newGrade?->code, $line->promotion_pct, $line->manager_adjust_pct,
            $line->hr_adjust_pct, $line->hr_reason, number_format($line->totalPct(), 2, '.', ''), $line->increase_amount,
            number_format($line->gross('new'), 2, '.', ''),
        ]));
    }

    /**
     * Checks an edited review file and saves nothing. Only the editable columns are read; the others are ignored.
     *
     * @param  list<array{row: int, cells: array<string, string>}>  $rows
     * @return array{errors: list<array{row: int, column: string, problem: string}>, changes: list<array{row: int, line_id: int, name: string, columns: list<string>, values: array<string, mixed>}>, unchanged: int, total: int}
     */
    public function check(HrCompReview $review, array $rows, User $actor): array
    {
        $this->assertOpen($review, $actor);

        $lines = $review->lines()->with(['user:id,name,email', 'newGrade:id,code'])->get()->keyBy(fn (HrCompReviewLine $line): string => strtolower((string) $line->user?->email));
        $grades = HrGrade::query()->get()->keyBy(fn (HrGrade $grade): string => strtolower($grade->code));
        $errors = [];
        $changes = [];
        $unchanged = 0;
        $seen = [];

        foreach ($rows as $row) {
            $cells = $row['cells'];
            $problems = [];
            $email = strtolower($cells['email'] ?? '');
            $line = $lines->get($email);

            if ($email === '' || $line === null) {
                $problems['email'] = $email === '' ? 'This cannot be empty.' : 'Nobody with this email is in the review.';
            } elseif (isset($seen[$email])) {
                $problems['email'] = 'This person is also on row '.$seen[$email].'. Keep one row for each person.';
            } elseif ($line->user_id === $actor->id) {
                $problems['email'] = 'This is your own line. Someone else in HR calibrates it.';
            }

            $seen[$email] ??= $row['row'];
            $values = [];

            foreach (['rating' => [0, 5], 'correction_pct' => [-50, 50], 'hr_adjust_pct' => [-50, 50]] as $column => [$low, $high]) {
                if (! array_key_exists($column, $cells)) {
                    continue;
                }

                $number = $cells[$column] === '' ? null : CsvSheet::number($cells[$column]);

                if ($cells[$column] !== '' && ($number === null || $number < $low || $number > $high)) {
                    $problems[$column] = 'Enter a number from '.$low.' to '.$high.', or leave it empty.';
                }

                $values[$column] = $column === 'rating' ? $number : ($number ?? 0.0);
            }

            if (array_key_exists('promoted', $cells)) {
                $answer = strtolower($cells['promoted']);

                if (! in_array($answer, ['', 'yes', 'no', 'y', 'n', '1', '0', 'true', 'false'], true)) {
                    $problems['promoted'] = 'Write yes or no.';
                }

                $values['promoted'] = in_array($answer, ['yes', 'y', '1', 'true'], true);
            }

            if (array_key_exists('new_grade', $cells)) {
                $grade = $cells['new_grade'] === '' ? null : $grades->get(strtolower($cells['new_grade']));

                if ($cells['new_grade'] !== '' && $grade === null) {
                    $problems['new_grade'] = 'No grade has this code.';
                }

                $values['new_grade_id'] = $grade?->id;
            }

            if (array_key_exists('hr_reason', $cells)) {
                $values['hr_reason'] = mb_substr($cells['hr_reason'], 0, 300);
            }

            if (abs((float) ($values['hr_adjust_pct'] ?? 0)) > 0.0001 && trim((string) ($values['hr_reason'] ?? $line?->hr_reason)) === '') {
                $problems['hr_reason'] = 'Say why HR adjusts this proposal.';
            }

            if ($problems !== []) {
                foreach ($problems as $column => $problem) {
                    $errors[] = ['row' => $row['row'], 'column' => $column, 'problem' => $problem];
                }

                continue;
            }

            $columns = $this->differences($line, $values);

            if ($columns === []) {
                $unchanged++;

                continue;
            }

            $changes[] = ['row' => $row['row'], 'line_id' => $line->id, 'name' => (string) $line->user?->name, 'columns' => $columns, 'values' => $values];
        }

        return ['errors' => $errors, 'changes' => $changes, 'unchanged' => $unchanged, 'total' => count($rows)];
    }

    /**
     * Checks the file again and saves the rows without problems in one go.
     *
     * @param  list<array{row: int, cells: array<string, string>}>  $rows
     * @return array{errors: list<array{row: int, column: string, problem: string}>, changes: list<array<string, mixed>>, unchanged: int, total: int}
     */
    public function apply(HrCompReview $review, array $rows, User $actor): array
    {
        $checked = $this->check($review, $rows, $actor);
        $lines = $review->lines()->with('user:id,name')->get()->keyBy('id');

        DB::transaction(function () use ($checked, $lines, $actor): void {
            foreach ($checked['changes'] as $change) {
                $this->calibrate($lines->get($change['line_id']), $change['values'], $actor, audit: false);
            }
        });

        $this->audit->record('hr_comp_review_uploaded', $actor, 'hr_comp_review', $review->id, null, ['saved' => count($checked['changes']), 'with_errors' => count($checked['errors'])]);

        return $checked;
    }

    /**
     * Works a line out from the review's rules and saves it: inflation for the person's country, merit from the
     * matrix, the promotion increase when promoted, then the increase applied to gross or basic pay.
     */
    public function work(HrCompReviewLine $line, HrCompReview $review): void
    {
        $byCountry = (array) ($review->inflation_by_country ?? []);
        $line->inflation_pct = number_format((float) ($line->country !== null && isset($byCountry[$line->country]) ? $byCountry[$line->country] : $review->inflation_pct), 2, '.', '');
        $line->merit_pct = number_format(MeritMatrix::merit($review->merit_matrix, $line->rating === null ? null : (float) $line->rating, $line->compa_ratio === null ? null : (float) $line->compa_ratio), 2, '.', '');
        $line->promotion_pct = number_format($line->promoted ? (float) $review->promotion_pct : 0.0, 2, '.', '');

        $parts = $line->parts();
        $pct = $line->totalPct();
        [$increase, $new] = self::raise($parts, $pct, $review->basis);

        $line->increase_amount = number_format($increase, 2, '.', '');
        $line->new_pay = json_encode(array_map(fn (float $amount): string => number_format($amount, 2, '.', ''), $new));
        $line->save();
    }

    /**
     * Applies an increase in percent to pay. On gross pay every part rises by it, any cent of rounding going to basic
     * so the parts add up to the gross increase; on basic pay only basic rises.
     *
     * @param  array<string, float>  $parts
     * @return array{0: float, 1: array<string, float>} The increase a month and the new parts.
     */
    public static function raise(array $parts, float $pct, string $basis): array
    {
        if ($basis === 'basic') {
            $increase = round(($parts['basic'] ?? 0) * $pct / 100, 2);

            return [$increase, ['basic' => round(($parts['basic'] ?? 0) + $increase, 2)] + $parts];
        }

        $increase = round(array_sum($parts) * $pct / 100, 2);
        $new = array_map(fn (float $amount): float => round($amount * (1 + $pct / 100), 2), $parts);
        $new['basic'] = round(($new['basic'] ?? 0) + round(array_sum($parts) + $increase - array_sum($new), 2), 2);

        return [$increase, $new];
    }

    /**
     * Who in a review the manager sees: their direct reports today.
     *
     * @return Collection<int, HrCompReviewLine>
     */
    public function teamLines(HrCompReview $review, User $manager): Collection
    {
        return $review->lines()
            ->whereHas('user', fn ($query) => $query->where('reports_to_id', $manager->id)->whereKeyNot($manager->id))
            ->with(['user:id,name,reports_to_id', 'newGrade:id,code,name'])
            ->get()
            ->sortBy(fn (HrCompReviewLine $line): string => (string) $line->user?->name)
            ->values();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function rules(array $input): array
    {
        $byCountry = [];

        foreach ((array) ($input['inflation_by_country'] ?? []) as $row) {
            $country = strtoupper(trim((string) ($row['country'] ?? '')));

            if (preg_match('/^[A-Z]{2}$/', $country) === 1 && is_numeric($row['pct'] ?? null)) {
                $byCountry[$country] = round((float) $row['pct'], 2);
            }
        }

        return [
            'name' => $input['name'],
            'effective_on' => $input['effective_on'],
            'basis' => $input['basis'] ?? 'gross',
            'inflation_pct' => number_format((float) ($input['inflation_pct'] ?? 0), 2, '.', ''),
            'inflation_by_country' => $byCountry === [] ? null : $byCountry,
            'merit_matrix' => MeritMatrix::clean((array) ($input['matrix'] ?? [])),
            'promotion_pct' => number_format((float) ($input['promotion_pct'] ?? 0), 2, '.', ''),
            'budget_pct' => number_format((float) ($input['budget_pct'] ?? 0), 2, '.', ''),
            'manager_points' => number_format((float) ($input['manager_points'] ?? 2), 2, '.', ''),
        ];
    }

    /**
     * People promoted during the review's year, with the grade they were promoted to.
     *
     * @param  Collection<int, User>  $people
     * @return array<int, int|null>
     */
    private function promotions(HrCompReview $review, Collection $people): array
    {
        $found = [];

        EmployeeMovement::query()
            ->whereIn('user_id', $people->pluck('id'))
            ->where('kind', 'promotion')
            ->whereIn('status', [EmployeeMovement::APPROVED, EmployeeMovement::APPLIED])
            ->whereDate('effective_on', '>=', $review->year.'-01-01')
            ->whereDate('effective_on', '<=', $review->effective_on->toDateString())
            ->orderBy('effective_on')
            ->get(['id', 'user_id', 'changes'])
            ->each(function (EmployeeMovement $movement) use (&$found): void {
                $grade = $movement->changes['grade_id']['to'] ?? null;
                $found[$movement->user_id] = $grade === null ? null : (int) $grade;
            });

        return $found;
    }

    /**
     * Records a line's new pay: a movement prepared by the review's preparer and approved by the finaliser, or one
     * left waiting when the line is about either of them. Without the Movements module, the pay is recorded at once.
     */
    private function changePay(HrCompReview $review, HrCompReviewLine $line, User $person, ?User $preparer, User $actor): string
    {
        $new = $line->parts('new');
        $reason = mb_substr($review->name.': '.number_format($line->totalPct(), 2).'% increase'.($line->promoted ? ' with promotion' : ''), 0, 200);

        if (! class_exists(Movements::class)) {
            $pay = app(Pay::class)->record($person, [...$new, 'currency' => $line->currency, 'effective_on' => $review->effective_on->toDateString(), 'reason' => $reason], $actor);
            $line->update(['movement_id' => null]);

            return $pay->exists ? 'changed' : 'skipped';
        }

        $movements = app(Movements::class);
        $maker = $preparer !== null && $preparer->id !== $person->id && $this->access->managesPerson($preparer, $person) ? $preparer : $actor;
        $fields = $line->promoted && $line->new_grade_id !== null ? ['grade_id' => $line->new_grade_id] : [];
        $movement = $movements->raise($person, [
            'kind' => $fields === [] ? 'pay_change' : 'promotion',
            'effective_on' => $review->effective_on->toDateString(),
            'reason' => $reason,
            'fields' => $fields,
            'pay' => [...array_map(fn (float $amount): string => number_format($amount, 2, '.', ''), $new), 'currency' => $line->currency],
        ], $maker);

        $line->update(['movement_id' => $movement->id]);

        if ($maker->id === $actor->id || $person->id === $actor->id) {
            return 'waiting';
        }

        $movements->approve($movement, 'Finalised with '.$review->name.'.', $actor);

        return 'changed';
    }

    /** Whether the pay in force now differs from the pay the line was worked out on: another currency or any part. */
    private function payChangedSince(HrCompReviewLine $line, ?EmployeePay $now): bool
    {
        if ($now === null || $now->currency !== $line->currency) {
            return true;
        }

        foreach ($line->parts() as $part => $amount) {
            if (abs($now->amount($part) - $amount) > 0.004) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, float> */
    private function partsOf(EmployeePay $pay): array
    {
        $parts = [];

        foreach (array_keys(EmployeePay::PARTS) as $part) {
            $parts[$part] = $pay->amount($part);
        }

        return $parts;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return list<string>
     */
    private function differences(HrCompReviewLine $line, array $values): array
    {
        $columns = [];
        $now = [
            'rating' => $line->rating === null ? null : (float) $line->rating,
            'correction_pct' => (float) $line->correction_pct,
            'promoted' => $line->promoted,
            'new_grade_id' => $line->new_grade_id,
            'hr_adjust_pct' => (float) $line->hr_adjust_pct,
            'hr_reason' => (string) $line->hr_reason,
        ];

        foreach ($values as $column => $value) {
            $was = $now[$column] ?? null;

            if ($was === null || $value === null) {
                $same = $was === $value;
            } elseif (is_float($was) || is_float($value)) {
                $same = abs((float) $was - (float) $value) < 0.0001;
            } else {
                $same = $was == $value;
            }

            if (! $same) {
                $columns[] = $column === 'new_grade_id' ? 'new_grade' : $column;
            }
        }

        return $columns;
    }

    /**
     * Who approves the review: HR for its company, or HR for the whole group when it has none.
     *
     * @return array{about: int|null, group: bool}
     */
    private function subject(HrCompReview $review): array
    {
        return ['about' => $review->company_id === null ? null : (int) $review->company_id, 'group' => $review->company_id === null];
    }

    private function assertOpen(HrCompReview $review, User $actor): void
    {
        $this->authorizeReview($review, $actor);

        if (! $review->isOpen()) {
            throw new LeaveDenied('This review is finalised, so it no longer changes.');
        }
    }

    private function tellManagers(HrCompReview $review, User $actor): void
    {
        $managerIds = $review->lines()->whereNotNull('manager_id')->distinct()->pluck('manager_id');

        User::query()->whereIn('id', $managerIds)->where('is_active', true)->get()->each(fn (User $manager) => $manager->notify(new HrNotice(
            HrNotice::COMP_REVIEW_OPEN,
            $review->name.' is open for your team',
            'See the proposed increases for the people who report to you and adjust them within '.$this->points((float) $review->manager_points).' either way, with a reason.',
            route('hr.rewards.reviews.team', $review),
        )));
    }

    private function points(float $points): string
    {
        return rtrim(rtrim(number_format($points, 2), '0'), '.').' '.($points == 1.0 ? 'point' : 'points');
    }
}
