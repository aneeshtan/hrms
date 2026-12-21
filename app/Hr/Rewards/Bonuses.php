<?php

namespace App\Hr\Rewards;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\Org\Pay;
use App\Hr\Payroll\PayAccess;
use App\Models\EmployeePay;
use App\Models\HrBonusLine;
use App\Models\HrBonusRun;
use App\Models\User;
use App\Settings\SettingsStore;
use App\Team\Departments;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The yearly bonus. A person's amount is their basic (or gross) monthly pay × the bonus months of their grade (or the
 * company's own figure for it) × the multiplier of their rating band × the share of the year they served. Someone
 * joining in the year has their bonus prorated by the months they served; someone joining on or after the cut-off
 * (1 October by default) or leaving within the year gets none. Amounts are kept to the cent and never rounded to
 * whole numbers. One person in HR prepares a run and someone else approves it; then it is downloaded for payroll.
 */
final class Bonuses
{
    public const SETTING = 'hr_bonus_rules';

    /** The payroll file, one row per person with a bonus. */
    public const COLUMNS = ['employee_no', 'name', 'email', 'currency', 'bonus', 'pay_on'];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly SettingsStore $settings,
        private readonly SecondPerson $second,
        private readonly PayPosition $position,
        private readonly RatingSource $ratings,
        private readonly PayAccess $payAccess,
        private readonly HrAccess $access,
    ) {}

    /**
     * The bonus rules HR keeps: basis, cut-off for joiners (month-day), the multipliers and bonus months by company.
     *
     * @return array{basis: string, cutoff: string, multipliers: array<string, float>, months_override: array<string, array<string, float>>}
     */
    public function rules(): array
    {
        $saved = (array) $this->settings->get(self::SETTING, []);
        $multipliers = MeritMatrix::DEFAULT_MULTIPLIERS;

        foreach ((array) ($saved['multipliers'] ?? []) as $band => $value) {
            if (array_key_exists((string) $band, $multipliers) && is_numeric($value)) {
                $multipliers[(string) $band] = (float) $value;
            }
        }

        return [
            'basis' => in_array($saved['basis'] ?? null, array_keys(HrBonusRun::BASES), true) ? $saved['basis'] : 'basic',
            'cutoff' => preg_match('/^\d{2}-\d{2}$/', (string) ($saved['cutoff'] ?? '')) === 1 ? $saved['cutoff'] : '10-01',
            'multipliers' => $multipliers,
            'months_override' => (array) ($saved['months_override'] ?? []),
        ];
    }

    /**
     * @param  array{basis: string, cutoff: string, multipliers: array<string, mixed>, months_override?: list<array{company_id: int|string|null, grade_id: int|string|null, months: float|string|null}>}  $input
     */
    public function saveRules(array $input, User $actor): void
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->access->authorizeGroup($actor);

        $override = [];

        foreach ($input['months_override'] ?? [] as $row) {
            if (! empty($row['company_id']) && ! empty($row['grade_id']) && is_numeric($row['months'] ?? null)) {
                $override[(string) (int) $row['company_id']][(string) (int) $row['grade_id']] = round((float) $row['months'], 2);
            }
        }

        $multipliers = [];

        foreach (array_keys(MeritMatrix::DEFAULT_MULTIPLIERS) as $band) {
            $multipliers[$band] = round(max(0, min(5, (float) ($input['multipliers'][$band] ?? MeritMatrix::DEFAULT_MULTIPLIERS[$band]))), 2);
        }

        $this->settings->set(self::SETTING, ['basis' => $input['basis'], 'cutoff' => $input['cutoff'], 'multipliers' => $multipliers, 'months_override' => $override], $actor);
    }

    /**
     * Prepares a run for a year and works out every line: for one company with its branches, or for the whole group
     * when no company is given (HR for the whole group only).
     *
     * @param  array{year: int|string, pay_on: string, basis?: string|null, joined_before?: string|null, company_id?: int|string|null}  $input
     */
    public function prepare(array $input, User $actor): HrBonusRun
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $companyId = empty($input['company_id']) ? null : (int) $input['company_id'];
        $this->payAccess->authorizeRunFor($actor, $companyId);

        $year = (int) $input['year'];
        $rules = $this->rules();
        $payOn = CarbonImmutable::parse($input['pay_on']);

        if ($payOn->lt(CarbonImmutable::create($year, 12, 1)) || $payOn->gt(CarbonImmutable::create($year + 1, 3, 31))) {
            throw new LeaveDenied('Pay the bonus in December '.$year.' or by 31 March '.($year + 1).'.');
        }

        $run = DB::transaction(function () use ($input, $year, $rules, $actor, $companyId): HrBonusRun {
            $run = HrBonusRun::query()->create([
                'company_id' => $companyId,
                'year' => $year,
                'basis' => ($input['basis'] ?? null) ?: $rules['basis'],
                'joined_before' => ($input['joined_before'] ?? null) ?: $year.'-'.$rules['cutoff'],
                'pay_on' => $input['pay_on'],
                'multipliers' => $rules['multipliers'],
                'status' => HrBonusRun::DRAFT,
                'prepared_by' => $actor->id,
            ]);

            $this->calculate($run, $rules['months_override']);

            return $run;
        });

        $this->audit->record('hr_bonus_run_prepared', $actor, 'hr_bonus_run', $run->id, null, ['year' => $run->year, 'lines' => $run->lines()->count()]);
        $this->second->ask($actor, 'The bonus of '.$run->year.' is waiting for approval', route('hr.rewards.bonus.show', $run), $run->company_id, group: $run->company_id === null);

        return $run;
    }

    /** Works a draft run out again, after pay, grades or ratings changed. Whoever does so becomes its preparer. */
    public function recalculate(HrBonusRun $run, User $actor): HrBonusRun
    {
        $this->assertDraft($run, $actor);

        DB::transaction(function () use ($run, $actor): void {
            $this->calculate($run, $this->rules()['months_override']);
            $run->update(['prepared_by' => $actor->id]);
        });
        $this->audit->record('hr_bonus_run_recalculated', $actor, 'hr_bonus_run', $run->id, null, ['year' => $run->year]);

        return $run;
    }

    public function approve(HrBonusRun $run, User $actor): HrBonusRun
    {
        $this->assertDraft($run, $actor);
        $this->second->assertMayApprove($run->prepared_by, $actor, 'this bonus run', $run->company_id, group: $run->company_id === null);

        if ($this->hasOwnLine($run, $actor)) {
            throw new LeaveDenied('Your own bonus is in this run, so another person in HR, or an administrator, approves it.');
        }

        $run->update(['status' => HrBonusRun::APPROVED, 'approved_by' => $actor->id, 'approved_at' => now()]);
        $this->audit->record('hr_bonus_run_approved', $actor, 'hr_bonus_run', $run->id, null, ['year' => $run->year]);

        return $run;
    }

    /** Whether the person has an eligible line in the run, so approving it would approve their own bonus. */
    public function hasOwnLine(HrBonusRun $run, User $person): bool
    {
        return $run->lines()->where('user_id', $person->id)->where('eligible', true)->exists();
    }

    /**
     * The bonus of one person, from their pay, grade bonus months, rating and joining date. Not rounded beyond cents.
     *
     * @param  array<string, float>  $multipliers
     * @return array{eligible: bool, note: string|null, months_served: float, bonus_months: float, multiplier: float, base: float, amount: float}
     */
    public static function work(?CarbonImmutable $joinedOn, ?CarbonImmutable $leftOn, int $year, CarbonImmutable $joinedBefore, float $base, float $bonusMonths, ?float $rating, array $multipliers): array
    {
        $multiplier = MeritMatrix::multiplier($multipliers, $rating);
        $served = self::monthsServed($joinedOn, $year);
        $result = ['eligible' => false, 'note' => null, 'months_served' => $served, 'bonus_months' => $bonusMonths, 'multiplier' => $multiplier, 'base' => $base, 'amount' => 0.0];

        if ($joinedOn === null) {
            return ['note' => 'No joining date on file.'] + $result;
        }

        if ($joinedOn->gte($joinedBefore)) {
            return ['note' => 'Joined on or after '.$joinedBefore->format('j M Y').'.'] + $result;
        }

        if ($leftOn !== null && $leftOn->year <= $year) {
            return ['note' => 'Left on '.$leftOn->format('j M Y').'.'] + $result;
        }

        $amount = round($base * $bonusMonths * $multiplier * $served / 12, 2);

        return ['eligible' => true, 'note' => $served < 12 ? 'Prorated: '.rtrim(rtrim(number_format($served, 2), '0'), '.').' months served.' : null, 'amount' => $amount] + $result;
    }

    /**
     * The months of the year someone served: twelve when they joined before it; otherwise the share of the joining
     * month from the joining day on, plus the whole months after it.
     */
    public static function monthsServed(?CarbonImmutable $joinedOn, int $year): float
    {
        if ($joinedOn === null || $joinedOn->year < $year) {
            return 12.0;
        }

        if ($joinedOn->year > $year) {
            return 0.0;
        }

        $daysInMonth = $joinedOn->daysInMonth;
        $share = ($daysInMonth - $joinedOn->day + 1) / $daysInMonth;

        return round($share + (12 - $joinedOn->month), 4);
    }

    /**
     * The approved run as a CSV file for payroll: everyone with a bonus. Downloading it is noted in the audit log once.
     */
    public function payrollCsv(HrBonusRun $run, User $actor): string
    {
        $this->authorizeRun($run, $actor);

        if (! $run->isApproved()) {
            throw new LeaveDenied('Payroll gets the bonus once it is approved.');
        }

        $lines = $run->lines()->where('eligible', true)->with('user.employeeProfile')->get()->filter(fn (HrBonusLine $line): bool => (float) $line->amount > 0);
        $this->audit->record(Pay::VIEWED, $actor, 'hr_bonus_run', $run->id, null, null, ['shown' => ['bonus'], 'scope' => 'payroll file', 'count' => $lines->count()]);

        return CsvSheet::write(self::COLUMNS, $lines->sortBy(fn (HrBonusLine $line): string => (string) $line->user?->name)->map(fn (HrBonusLine $line): array => [
            $line->user?->employeeProfile?->employee_no, $line->user?->name, $line->user?->email, $line->currency, $line->amount, $run->pay_on->toDateString(),
        ]));
    }

    /**
     * Refuses unless the person holds Manage HR and works with the pay of everyone the run is for.
     *
     * @throws AuthorizationException
     */
    public function authorizeRun(HrBonusRun $run, User $actor): void
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->payAccess->authorizeRunFor($actor, $run->company_id);
    }

    /**
     * The runs the person works with: those of the companies whose pay they see, and group-wide runs for HR of the
     * whole group with pay. Newest first.
     *
     * @return Collection<int, HrBonusRun>
     */
    public function runsFor(User $actor): Collection
    {
        return $this->payAccess->scope($actor)->constrainByCompany(HrBonusRun::query())
            ->withCount('lines')
            ->with(['preparer:id,name', 'approver:id,name'])
            ->orderByDesc('year')
            ->orderByDesc('id')
            ->get()
            ->filter(fn (HrBonusRun $run): bool => $this->payAccess->coversRunFor($actor, $run->company_id))
            ->values();
    }

    /**
     * @return Collection<int, HrBonusLine>
     */
    public function lines(HrBonusRun $run): Collection
    {
        return $run->lines()->with(['user:id,name', 'grade:id,code'])->get()->sortBy(fn (HrBonusLine $line): string => (string) $line->user?->name)->values();
    }

    /**
     * Works out a line for everyone the run is for, two hundred people at a time.
     *
     * @param  array<string, array<string, float>>  $override
     */
    private function calculate(HrBonusRun $run, array $override): void
    {
        $run->lines()->delete();

        $asAt = CarbonImmutable::create($run->year, 12, 31);
        $staff = Departments::staff(User::query())
            ->when($run->company_id !== null, fn ($query) => $query->whereHas('employeeProfile', fn ($profile) => $profile->whereIn('company_id', PayAccess::withBranches($run->company_id))))
            ->with(['employeeProfile.grade', 'employeeProfile.company']);

        $staff->chunkById(200, function (Collection $people) use ($run, $override, $asAt): void {
            $this->calculateFor($run, $override, $people, $asAt);
        });
    }

    /**
     * @param  array<string, array<string, float>>  $override
     * @param  Collection<int, User>  $people
     */
    private function calculateFor(HrBonusRun $run, array $override, Collection $people, CarbonImmutable $asAt): void
    {
        $pays = $this->position->currentPays($people, $asAt);

        foreach ($people as $person) {
            $pay = $pays->get($person->id);
            $profile = $person->employeeProfile;

            if ($pay === null || $profile === null || $profile->isConsultant()) {
                continue;
            }

            $grade = $profile->grade;
            $months = (float) ($override[(string) $profile->company_id][(string) $grade?->id] ?? $grade?->bonus_months ?? 0);
            $rating = $this->ratings->for($person, $run->year);
            $worked = self::work($profile->joined_on, $profile->left_on, $run->year, $run->joined_before, $this->base($pay, $run->basis), $months, $rating, $run->multipliers);

            HrBonusLine::query()->create([
                'bonus_run_id' => $run->id,
                'user_id' => $person->id,
                'grade_id' => $grade?->id,
                'eligible' => $worked['eligible'],
                'note' => $worked['note'] ?? ($rating === null ? 'No rating: the no-rating multiplier is used.' : null),
                'rating' => $rating,
                'bonus_months' => number_format($months, 2, '.', ''),
                'months_served' => number_format($worked['months_served'], 2, '.', ''),
                'multiplier' => number_format($worked['multiplier'], 2, '.', ''),
                'currency' => $pay->currency,
                'base_amount' => number_format($worked['base'], 2, '.', ''),
                'amount' => number_format($worked['amount'], 2, '.', ''),
            ]);
        }
    }

    private function base(EmployeePay $pay, string $basis): float
    {
        return $basis === 'gross' ? $pay->gross() : $pay->amount('basic');
    }

    private function assertDraft(HrBonusRun $run, User $actor): void
    {
        $this->authorizeRun($run, $actor);

        if ($run->isApproved()) {
            throw new LeaveDenied('This bonus run is approved, so it no longer changes.');
        }
    }
}
