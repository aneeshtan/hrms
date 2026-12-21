<?php

namespace App\Hr\Rewards;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Models\HrCompany;
use App\Models\HrGrade;
use App\Models\HrSalaryRange;
use App\Models\HrSalaryRangeSet;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Salary ranges by grade. HR enters a set of ranges, by form or from a CSV file, and someone else in HR approves it.
 * The ranges in force are those of the latest approved set whose date has come; within it a range for the person's
 * own company wins over one for the whole group. A set can be limited to one kind of company (company or branch).
 */
final class SalaryRanges
{
    /** The columns of a range file, in the order of its template. */
    public const COLUMNS = ['grade_code', 'company', 'city_tier', 'currency', 'min', 'mid', 'max'];

    public const REQUIRED = ['grade_code', 'currency', 'min', 'mid', 'max'];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly SecondPerson $second,
        private readonly HrAccess $access,
    ) {}

    /**
     * The approved monthly range of a grade, for a company when it has its own. Null when no approved set covers it.
     *
     * @return array{currency: string, min: float, mid: float, max: float}|null
     */
    public static function rangeFor(?HrCompany $company, ?HrGrade $grade, ?CarbonInterface $asAt = null): ?array
    {
        if ($grade === null) {
            return null;
        }

        $set = self::setInForce($company, $asAt);

        if ($set === null) {
            return null;
        }

        $companies = array_values(array_filter([$company?->id, $company?->parent_id]));
        $ranges = HrSalaryRange::query()
            ->where('range_set_id', $set->id)
            ->where('grade_id', $grade->id)
            ->where(fn ($query) => $query->whereNull('company_id')->when($companies !== [], fn ($inner) => $inner->orWhereIn('company_id', $companies)))
            ->orderBy('id')
            ->get();

        return self::pick($ranges, $company);
    }

    /**
     * The range that applies to a company among the ranges of one grade in one set, in id order: the company's own
     * first, then its parent's, then the group's; a range without a city tier before one with.
     *
     * @param  Collection<int, HrSalaryRange>  $ranges
     * @return array{currency: string, min: float, mid: float, max: float}|null
     */
    public static function pick(Collection $ranges, ?HrCompany $company): ?array
    {
        $companies = array_values(array_filter([$company?->id, $company?->parent_id]));
        $rank = fn (HrSalaryRange $range): int => match (true) {
            $company !== null && $range->company_id === $company->id => 0,
            $range->company_id !== null => 1,
            default => 2,
        } * 2 + ($range->city_tier === null ? 0 : 1);

        return $ranges
            ->filter(fn (HrSalaryRange $range): bool => $range->company_id === null || in_array($range->company_id, $companies, true))
            ->sortBy($rank)
            ->first()?->toRange();
    }

    /** The latest approved set in force on a date for a company's kind: a set for that kind wins over a general one. */
    public static function setInForce(?HrCompany $company = null, ?CarbonInterface $asAt = null): ?HrSalaryRangeSet
    {
        $kind = $company?->kind;

        return HrSalaryRangeSet::query()
            ->where('status', HrSalaryRangeSet::APPROVED)
            ->whereDate('effective_on', '<=', ($asAt ?? LeaveDesk::today())->toDateString())
            ->where(fn ($query) => $query->whereNull('company_kind')->when($kind !== null, fn ($inner) => $inner->orWhere('company_kind', $kind)))
            ->orderByDesc('effective_on')
            ->orderByRaw('case when company_kind is null then 1 else 0 end')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @param  array{name: string, effective_on: string, company_kind?: string|null, city_tier?: string|null}  $input
     */
    public function createSet(array $input, User $actor): HrSalaryRangeSet
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->access->authorizeGroup($actor);

        $set = HrSalaryRangeSet::query()->create([
            'name' => $input['name'],
            'effective_on' => $input['effective_on'],
            'company_kind' => ($input['company_kind'] ?? null) ?: null,
            'city_tier' => ($input['city_tier'] ?? null) ?: null,
            'status' => HrSalaryRangeSet::DRAFT,
            'prepared_by' => $actor->id,
        ]);

        $this->audit->record('hr_range_set_created', $actor, 'hr_salary_range_set', $set->id, null, ['name' => $set->name, 'effective_on' => $set->effective_on->toDateString()]);

        return $set;
    }

    /**
     * Adds a range to a draft set, or replaces the one for the same grade, company and city tier.
     *
     * @param  array{grade_id: int, company_id?: int|null, city_tier?: string|null, currency: string, min: float|string, mid: float|string, max: float|string}  $input
     */
    public function saveRange(HrSalaryRangeSet $set, array $input, User $actor): HrSalaryRange
    {
        $this->assertDraft($set, $actor);
        $this->authorizeRangeCompany($actor, isset($input['company_id']) && $input['company_id'] !== '' ? (int) $input['company_id'] : null);
        [$min, $mid, $max] = [(float) $input['min'], (float) $input['mid'], (float) $input['max']];

        if ($min < 0 || $min > $mid || $mid > $max) {
            throw new LeaveDenied('The minimum cannot be above the midpoint, nor the midpoint above the maximum.');
        }

        $range = $this->upsert($set, $input);
        $this->markPreparer($set, $actor);
        $this->audit->record('hr_salary_range_saved', $actor, 'hr_salary_range_set', $set->id, null, ['grade_id' => $range->grade_id, 'company_id' => $range->company_id, 'city_tier' => $range->city_tier]);

        return $range;
    }

    public function removeRange(HrSalaryRange $range, User $actor): void
    {
        $this->assertDraft($range->rangeSet()->firstOrFail(), $actor);
        $this->authorizeRangeCompany($actor, $range->company_id);
        $range->delete();
        $this->markPreparer($range->rangeSet()->firstOrFail(), $actor);
        $this->audit->record('hr_salary_range_removed', $actor, 'hr_salary_range_set', $range->range_set_id, null, ['grade_id' => $range->grade_id, 'company_id' => $range->company_id]);
    }

    /** Asks someone else in HR to approve a draft set. */
    public function submit(HrSalaryRangeSet $set, User $actor): void
    {
        $this->assertDraft($set, $actor);

        if (! $set->ranges()->exists()) {
            throw new LeaveDenied('Add at least one range before asking for approval.');
        }

        $this->second->ask($actor, 'Salary ranges "'.$set->name.'" are waiting for approval', route('hr.rewards.range-sets.show', $set), group: true);
    }

    public function approve(HrSalaryRangeSet $set, User $actor): HrSalaryRangeSet
    {
        $this->second->assertMayApprove($set->prepared_by, $actor, 'this range set', group: true);

        if ($set->isApproved()) {
            throw new LeaveDenied('This range set is already approved.');
        }

        if (! $set->ranges()->exists()) {
            throw new LeaveDenied('A set without ranges cannot be approved.');
        }

        $set->update(['status' => HrSalaryRangeSet::APPROVED, 'approved_by' => $actor->id, 'approved_at' => now()]);
        $this->audit->record('hr_range_set_approved', $actor, 'hr_salary_range_set', $set->id, null, ['name' => $set->name, 'effective_on' => $set->effective_on->toDateString()]);

        return $set;
    }

    public function template(): string
    {
        return CsvSheet::write(self::COLUMNS, [['G5', '', '', 'USD', '3000', '4000', '5000']]);
    }

    /**
     * Checks the rows of a range file and saves nothing.
     *
     * @param  list<array{row: int, cells: array<string, string>}>  $rows
     * @return array{errors: list<array{row: int, column: string, problem: string}>, ranges: list<array{row: int, grade_id: int, grade: string, company_id: int|null, company: string|null, city_tier: string|null, currency: string, min: float, mid: float, max: float}>, total: int}
     */
    public function check(HrSalaryRangeSet $set, array $rows, User $actor): array
    {
        $this->assertDraft($set, $actor);

        $grades = HrGrade::query()->get()->keyBy(fn (HrGrade $grade): string => strtolower($grade->code));
        $companies = HrCompany::query()->get()->keyBy(fn (HrCompany $company): string => strtolower($company->name));
        $errors = [];
        $ranges = [];
        $seen = [];

        foreach ($rows as $row) {
            $cells = $row['cells'];
            $problems = [];

            foreach (self::REQUIRED as $column) {
                if (($cells[$column] ?? '') === '') {
                    $problems[$column] = 'This cannot be empty.';
                }
            }

            $grade = $grades->get(strtolower($cells['grade_code'] ?? ''));

            if (! isset($problems['grade_code']) && $grade === null) {
                $problems['grade_code'] = 'No grade has this code. Add it on Organisation first.';
            }

            $companyName = $cells['company'] ?? '';
            $company = $companyName === '' ? null : $companies->get(strtolower($companyName));

            if ($companyName !== '' && $company === null) {
                $problems['company'] = 'No company or branch has this name.';
            } elseif (! $this->access->managesCompany($actor, $company)) {
                $problems['company'] = $company === null ? 'Only HR for the whole group sets a range for the whole group. Name your company.' : 'This company is outside the people you look after.';
            }

            $currency = strtoupper($cells['currency'] ?? '');

            if (! isset($problems['currency']) && preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
                $problems['currency'] = 'Use a three-letter code such as USD or AED.';
            }

            $amounts = [];

            foreach (['min', 'mid', 'max'] as $column) {
                if (isset($problems[$column])) {
                    continue;
                }

                $amounts[$column] = CsvSheet::number($cells[$column] ?? '');

                if ($amounts[$column] === null || $amounts[$column] < 0) {
                    $problems[$column] = 'Enter a monthly amount of 0 or more.';
                }
            }

            if (count(array_filter($amounts, fn (?float $amount): bool => $amount !== null)) === 3 && ! ($amounts['min'] <= $amounts['mid'] && $amounts['mid'] <= $amounts['max'])) {
                $problems['mid'] = 'The minimum cannot be above the midpoint, nor the midpoint above the maximum.';
            }

            $tier = ($cells['city_tier'] ?? '') === '' ? null : mb_substr($cells['city_tier'], 0, 20);
            $key = ($grade?->id ?? 0).'|'.($company?->id ?? 0).'|'.strtolower((string) $tier);

            if ($problems === [] && isset($seen[$key])) {
                $problems['grade_code'] = 'Row '.$seen[$key].' already gives a range for this grade, company and city tier.';
            }

            $seen[$key] ??= $row['row'];

            if ($problems !== []) {
                foreach ($problems as $column => $problem) {
                    $errors[] = ['row' => $row['row'], 'column' => $column, 'problem' => $problem];
                }

                continue;
            }

            $ranges[] = [
                'row' => $row['row'], 'grade_id' => $grade->id, 'grade' => $grade->code, 'company_id' => $company?->id, 'company' => $company?->name,
                'city_tier' => $tier, 'currency' => $currency, 'min' => $amounts['min'], 'mid' => $amounts['mid'], 'max' => $amounts['max'],
            ];
        }

        return ['errors' => $errors, 'ranges' => $ranges, 'total' => count($rows)];
    }

    /**
     * Checks the rows again and saves the ranges without problems, all in one go.
     *
     * @param  list<array{row: int, cells: array<string, string>}>  $rows
     * @return array{errors: list<array{row: int, column: string, problem: string}>, ranges: list<array<string, mixed>>, total: int}
     */
    public function apply(HrSalaryRangeSet $set, array $rows, User $actor): array
    {
        $checked = $this->check($set, $rows, $actor);

        DB::transaction(function () use ($set, $checked, $actor): void {
            foreach ($checked['ranges'] as $range) {
                $this->upsert($set, $range);
            }

            if ($checked['ranges'] !== []) {
                $this->markPreparer($set, $actor);
            }
        });

        $this->audit->record('hr_salary_ranges_uploaded', $actor, 'hr_salary_range_set', $set->id, null, ['saved' => count($checked['ranges']), 'with_errors' => count($checked['errors'])]);

        return $checked;
    }

    /**
     * Every set, newest first, with its ranges.
     *
     * @return Collection<int, HrSalaryRangeSet>
     */
    public function sets(): Collection
    {
        return HrSalaryRangeSet::query()->withCount('ranges')->with(['preparer:id,name', 'approver:id,name'])->orderByDesc('effective_on')->orderByDesc('id')->get();
    }

    private function assertDraft(HrSalaryRangeSet $set, User $actor): void
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);

        if ($set->isApproved()) {
            throw new LeaveDenied('This range set is approved, so it no longer changes. Prepare a new set from a later date.');
        }
    }

    /**
     * A range for a company is set by HR who looks after that company; a range for the whole group by HR for the group.
     *
     * @throws AuthorizationException
     */
    private function authorizeRangeCompany(User $actor, ?int $companyId): void
    {
        $companyId === null ? $this->access->authorizeGroup($actor) : $this->access->authorizeCompany($actor, $companyId);
    }

    /** Whoever changes the ranges of a draft becomes its preparer, so they cannot approve it themselves. */
    private function markPreparer(HrSalaryRangeSet $set, User $actor): void
    {
        if ($set->prepared_by !== $actor->id) {
            $set->update(['prepared_by' => $actor->id]);
        }
    }

    /** @param  array<string, mixed>  $input */
    private function upsert(HrSalaryRangeSet $set, array $input): HrSalaryRange
    {
        $tier = ($input['city_tier'] ?? null) ?: null;
        $companyId = isset($input['company_id']) && $input['company_id'] !== '' ? (int) $input['company_id'] : null;

        $range = HrSalaryRange::query()
            ->where('range_set_id', $set->id)
            ->where('grade_id', (int) $input['grade_id'])
            ->when($companyId === null, fn ($query) => $query->whereNull('company_id'), fn ($query) => $query->where('company_id', $companyId))
            ->when($tier === null, fn ($query) => $query->whereNull('city_tier'), fn ($query) => $query->where('city_tier', $tier))
            ->first() ?? new HrSalaryRange(['range_set_id' => $set->id, 'grade_id' => (int) $input['grade_id'], 'company_id' => $companyId, 'city_tier' => $tier]);

        $range->fill([
            'currency' => strtoupper((string) $input['currency']),
            'min_monthly' => number_format((float) $input['min'], 2, '.', ''),
            'mid_monthly' => number_format((float) $input['mid'], 2, '.', ''),
            'max_monthly' => number_format((float) $input['max'], 2, '.', ''),
        ])->save();

        return $range;
    }
}
