<?php

namespace App\Hr\Rewards;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\LeaveDesk;
use App\Hr\Org\Pay;
use App\Hr\Payroll\PayAccess;
use App\Models\EmployeePay;
use App\Models\HrMinimumWage;
use App\Models\HrSalaryRange;
use App\Models\User;
use App\Team\Departments;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Where each person's pay sits: their gross pay against the midpoint of their grade's range (the compa-ratio), and
 * whether it is below the range, above it, or below the minimum wage of the country they are employed in.
 */
final class PayPosition
{
    public const FLAGS = [
        'below_min' => 'Below the range',
        'above_max' => 'Above the range',
        'below_minimum_wage' => 'Below the minimum wage',
        'no_range' => 'No approved range',
        'other_currency' => 'Range in another currency',
    ];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PayAccess $payAccess,
    ) {}

    /** The minimum wage in force in a country on a date. */
    public static function minimumWage(?string $country, ?CarbonInterface $asAt = null): ?HrMinimumWage
    {
        if ($country === null || $country === '') {
            return null;
        }

        return HrMinimumWage::query()
            ->where('country', strtoupper($country))
            ->whereDate('effective_on', '<=', ($asAt ?? LeaveDesk::today())->toDateString())
            ->orderByDesc('effective_on')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * The position of one person's pay. Their employee file must be loaded with its company and grade.
     *
     * @return array{gross: float|null, currency: string|null, range: array{currency: string, min: float, mid: float, max: float}|null, compa_ratio: float|null, flags: list<string>}
     */
    public function of(User $person, ?EmployeePay $pay): array
    {
        $profile = $person->employeeProfile;

        return $this->position($pay, SalaryRanges::rangeFor($profile?->company, $profile?->grade), self::minimumWage($profile?->company?->country));
    }

    /**
     * Works out pay positions for many people with the ranges in force and the minimum wages read once, instead of
     * two or three queries a person. Each person's employee file must be loaded with its company and grade.
     *
     * @return Closure(User, EmployeePay|null): array{gross: float|null, currency: string|null, range: array{currency: string, min: float, mid: float, max: float}|null, compa_ratio: float|null, flags: list<string>}
     */
    public function resolver(?CarbonInterface $asAt = null): Closure
    {
        $asAt ??= LeaveDesk::today();
        $sets = [];
        $ranges = [];
        $wages = HrMinimumWage::query()
            ->whereDate('effective_on', '<=', $asAt->toDateString())
            ->orderByDesc('effective_on')
            ->orderByDesc('id')
            ->get()
            ->unique('country')
            ->keyBy('country');

        return function (User $person, ?EmployeePay $pay) use (&$sets, &$ranges, $wages, $asAt): array {
            $company = $person->employeeProfile?->company;
            $grade = $person->employeeProfile?->grade;
            $range = null;

            if ($grade !== null) {
                $kind = (string) $company?->kind;

                if (! array_key_exists($kind, $sets)) {
                    $sets[$kind] = SalaryRanges::setInForce($company, $asAt);
                }

                $set = $sets[$kind];

                if ($set !== null) {
                    $ranges[$set->id] ??= HrSalaryRange::query()->where('range_set_id', $set->id)->orderBy('id')->get()->groupBy('grade_id');
                    $range = SalaryRanges::pick($ranges[$set->id]->get($grade->id, collect()), $company);
                }
            }

            $country = $company?->country;

            return $this->position($pay, $range, $country === null || $country === '' ? null : $wages->get(strtoupper($country)));
        };
    }

    /**
     * @param  array{currency: string, min: float, mid: float, max: float}|null  $range
     * @return array{gross: float|null, currency: string|null, range: array{currency: string, min: float, mid: float, max: float}|null, compa_ratio: float|null, flags: list<string>}
     */
    private function position(?EmployeePay $pay, ?array $range, ?HrMinimumWage $wage): array
    {
        $gross = $pay?->gross();
        $flags = [];
        $compa = null;

        if ($range === null) {
            $flags[] = 'no_range';
        } elseif ($pay !== null && $range['currency'] !== $pay->currency) {
            $flags[] = 'other_currency';
        } elseif ($pay !== null) {
            $compa = $range['mid'] > 0 ? self::compaRatio($gross, $range['mid']) : null;

            if ($gross < $range['min']) {
                $flags[] = 'below_min';
            } elseif ($gross > $range['max']) {
                $flags[] = 'above_max';
            }
        }

        if ($pay !== null && $wage !== null && $wage->currency === $pay->currency && $gross < (float) $wage->monthly_amount) {
            $flags[] = 'below_minimum_wage';
        }

        return ['gross' => $gross, 'currency' => $pay?->currency, 'range' => $range, 'compa_ratio' => $compa, 'flags' => $flags];
    }

    /** Gross pay divided by the range midpoint, to three decimals. */
    public static function compaRatio(float $gross, float $mid): float
    {
        return round($gross / $mid, 3);
    }

    /**
     * The people on staff whose pay the person works with, a page at a time, with their pay position. A company
     * narrows the list to that company. Opening the list is noted once in the audit log.
     *
     * @return LengthAwarePaginator<int, array{person: User, gross: float|null, currency: string|null, range: array<string, mixed>|null, compa_ratio: float|null, flags: list<string>}>
     */
    public function everyone(User $actor, ?int $companyId = null, int $perPage = 50): LengthAwarePaginator
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->payAccess->authorizeAny($actor);

        $people = $this->payAccess->scope($actor)->constrainUsers(Departments::staff(User::query()))
            ->when($companyId !== null, fn ($query) => $query->whereHas('employeeProfile', fn ($profile) => $profile->where('company_id', $companyId)))
            ->with(['employeeProfile.company', 'employeeProfile.grade', 'department:id,name'])
            ->orderBy('name')
            ->paginate($perPage)
            ->withQueryString();
        $pays = $this->currentPays($people->getCollection());
        $resolve = $this->resolver();

        $people->setCollection($people->getCollection()->map(fn (User $person): array => ['person' => $person, ...$resolve($person, $pays->get($person->id))]));

        $this->noteListViewed($actor, 'everyone on staff', $people->total());

        return $people;
    }

    /**
     * Notes in the audit log, once for a page, that someone opened a list of people's pay or benefits.
     *
     * @param  list<string>  $shown
     */
    public function noteListViewed(User $actor, string $scope, int $count, array $shown = ['pay']): void
    {
        $this->audit->record(Pay::VIEWED, $actor, 'hr_rewards', $scope, null, null, ['shown' => $shown, 'scope' => $scope, 'count' => $count]);
    }

    /**
     * The pay in force today of many people at once, by person id.
     *
     * @param  Collection<int, User>  $people
     * @return Collection<int, EmployeePay>
     */
    public function currentPays(Collection $people, ?CarbonInterface $asAt = null): Collection
    {
        return EmployeePay::query()
            ->whereIn('user_id', $people->pluck('id'))
            ->whereDate('effective_on', '<=', ($asAt ?? LeaveDesk::today())->toDateString())
            ->orderByDesc('effective_on')
            ->orderByDesc('id')
            ->get()
            ->unique('user_id')
            ->keyBy('user_id');
    }

    /**
     * @param  array{country: string, currency: string, monthly_amount: float|string, effective_on: string}  $input
     */
    public function saveMinimumWage(array $input, User $actor): HrMinimumWage
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->payAccess->authorizeCountry($actor, $input['country']);

        $wage = HrMinimumWage::query()->create([
            'country' => strtoupper($input['country']),
            'currency' => strtoupper($input['currency']),
            'monthly_amount' => number_format((float) $input['monthly_amount'], 2, '.', ''),
            'effective_on' => $input['effective_on'],
            'created_by' => $actor->id,
        ]);

        $this->audit->record('hr_minimum_wage_saved', $actor, 'hr_minimum_wage', $wage->id, null, ['country' => $wage->country, 'currency' => $wage->currency, 'monthly_amount' => $wage->monthly_amount, 'effective_on' => $wage->effective_on->toDateString()]);

        return $wage;
    }

    public function removeMinimumWage(HrMinimumWage $wage, User $actor): void
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->payAccess->authorizeCountry($actor, $wage->country);
        $wage->delete();
        $this->audit->record('hr_minimum_wage_removed', $actor, 'hr_minimum_wage', $wage->id, null, ['country' => $wage->country]);
    }
}
