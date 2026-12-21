<?php

namespace App\Hr\Performance;

use App\Hr\Access\Scope;
use App\Models\HrAppraisalCycle;
use App\Models\User;
use App\Team\Departments;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Rating completion and distribution for a year. The people counted are those in that year's appraisal cycles, or
 * everyone active on staff when the year has no cycle (imported years), within the reach of whoever reads the report.
 * A person counts as rated when they have a final rating for the year. Every figure is counted in the database, so the
 * report costs the same few queries for ten people or two thousand.
 */
final class PerformanceReports
{
    /**
     * @return array{year: int, people: int, rated: int, by_company: list<array{label: string, people: int, rated: int, percent: float|null}>, by_department: list<array{label: string, people: int, rated: int, percent: float|null}>, bands: array<string, int>}
     */
    public function summary(int $year, ?Scope $scope = null): array
    {
        $scope ??= Scope::everyone();
        $hasCycle = HrAppraisalCycle::query()->where('year', $year)->exists();
        $people = fn (): Builder => $scope->constrainUsers($hasCycle
            ? User::query()->whereIn('users.id', fn ($inCycle) => $inCycle->select('hr_appraisals.user_id')->from('hr_appraisals')
                ->join('hr_appraisal_cycles', 'hr_appraisal_cycles.id', '=', 'hr_appraisals.cycle_id')
                ->where('hr_appraisal_cycles.year', $year))
            : User::query()->whereIn('users.id', Departments::staff(User::query())->select('id')), 'users.id');

        $rated = fn (Builder $query): Builder => $query->leftJoin('hr_ratings', fn ($join) => $join->on('hr_ratings.user_id', '=', 'users.id')
            ->where('hr_ratings.year', $year)->whereNotNull('hr_ratings.rating'));

        $totals = $rated($people())->selectRaw('count(*) as people, count(hr_ratings.id) as rated')->toBase()->first();

        $byCompany = $rated($people())
            ->leftJoin('employee_profiles', 'employee_profiles.user_id', '=', 'users.id')
            ->leftJoin('hr_companies', 'hr_companies.id', '=', 'employee_profiles.company_id')
            ->groupBy('hr_companies.id', 'hr_companies.name')
            ->selectRaw('hr_companies.name as label, count(*) as people, count(hr_ratings.id) as rated')
            ->toBase()->get();

        $byDepartment = $rated($people())
            ->leftJoin('departments', 'departments.id', '=', 'users.department_id')
            ->groupBy('departments.id', 'departments.name')
            ->selectRaw('departments.name as label, count(*) as people, count(hr_ratings.id) as rated')
            ->toBase()->get();

        $bands = array_fill_keys(array_keys(Scoring::BANDS), 0);

        $ratings = DB::table('hr_ratings')
            ->where('year', $year)
            ->whereNotNull('rating')
            ->whereIn('user_id', $people()->select('users.id'))
            ->groupBy('rating')
            ->selectRaw('rating, count(*) as people')
            ->get();

        foreach ($ratings as $row) {
            $bands[Scoring::band((float) $row->rating)] += (int) $row->people;
        }

        return [
            'year' => $year,
            'people' => (int) ($totals->people ?? 0),
            'rated' => (int) ($totals->rated ?? 0),
            'by_company' => $this->rows($byCompany, 'No company'),
            'by_department' => $this->rows($byDepartment, 'No department'),
            'bands' => $bands,
        ];
    }

    /**
     * The years there is anything to report on, newest first.
     *
     * @return list<int>
     */
    public function years(): array
    {
        return DB::table('hr_appraisal_cycles')->distinct()->pluck('year')
            ->merge(DB::table('hr_ratings')->distinct()->pluck('year'))
            ->map(fn (mixed $year): int => (int) $year)
            ->unique()->sortDesc()->values()->all();
    }

    /**
     * @param  iterable<object{label: string|null, people: int|string, rated: int|string}>  $groups
     * @return list<array{label: string, people: int, rated: int, percent: float|null}>
     */
    private function rows(iterable $groups, string $none): array
    {
        return collect($groups)
            ->groupBy(fn (object $group): string => $group->label ?? $none)
            ->map(function ($same, string $label): array {
                $people = (int) $same->sum('people');
                $rated = (int) $same->sum('rated');

                return ['label' => $label, 'people' => $people, 'rated' => $rated, 'percent' => $people === 0 ? null : round($rated / $people * 100, 1)];
            })
            ->sortBy('label')
            ->values()
            ->all();
    }
}
