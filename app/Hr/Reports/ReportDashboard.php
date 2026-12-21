<?php

namespace App\Hr\Reports;

use App\Hr\Attendance\AttendanceBook;
use App\Hr\Attendance\DayStatus;
use App\Hr\Reports\Builder\Audience;
use App\Hr\Reports\Builder\Catalogue;
use App\Hr\Reports\Builder\ReportDefinition;
use App\Hr\Reports\Builder\ReportRunner;
use App\Hr\Reports\Builder\ReportUnavailable;
use App\Models\HrSavedReport;
use App\Models\User;
use App\Support\IsoCodes;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * The Dashboard tab of the Reports page: tiles and charts over the people the viewer may read, counted exactly as the
 * ready-made figures count them (Workforce), plus the viewer's own grouped reports pinned as charts. HR and viewers get
 * their part of the group; a manager without HR access gets their own team.
 *
 * Attendance rates are worked out day by day by AttendanceBook over the last thirty days, a chunk of people at a time,
 * and kept for a few minutes per viewer so the page stays quick for a group of thousands.
 */
final class ReportDashboard
{
    public const ATTENDANCE_DAYS = 30;

    public const EXPIRY_WINDOWS = [30, 60, 90];

    /** How many groups a pinned chart shows. */
    public const TILE_BARS = 10;

    /** How long attendance rates are kept, in seconds. */
    private const ATTENDANCE_SECONDS = 600;

    private const PEOPLE_CHUNK = 200;

    /** The statuses that count as a working day for the absence and late rates. */
    private const COUNTED = [DayStatus::PRESENT, DayStatus::LATE, DayStatus::LEFT_EARLY, DayStatus::MISSING_OUT, DayStatus::ABSENT, DayStatus::EXPLAINED];

    public function __construct(
        private readonly Workforce $workforce,
        private readonly Catalogue $catalogue,
        private readonly ReportRunner $runner,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(Audience $audience): array
    {
        $today = $audience->today;

        return ($audience->readsHr ? $this->group($audience, $today) : $this->team($audience, $today)) + [
            'readsHr' => $audience->readsHr,
            'today' => $today,
            'pinned' => $this->pinned($audience),
        ];
    }

    /** @return array<string, mixed> */
    private function group(Audience $audience, CarbonImmutable $today): array
    {
        $figures = $this->workforce->within($audience->scope);
        $monthly = $figures->monthly($today);
        $overview = $figures->dashboard($today, $monthly);
        $byCompany = [];
        $byCountry = [];

        foreach ($overview['countries'] as $country) {
            $byCountry[] = ['label' => IsoCodes::countries()[$country['country']] ?? $country['country'], 'value' => $country['headcount']];

            foreach ($country['companies'] as $company) {
                $byCompany[] = ['label' => $company['name'], 'value' => $company['headcount']];
            }
        }

        usort($byCompany, fn (array $a, array $b): int => $b['value'] <=> $a['value'] ?: strnatcasecmp($a['label'], $b['label']));
        $expiring = [];

        foreach (self::EXPIRY_WINDOWS as $days) {
            $expiring[$days] = array_sum(array_column($figures->expiringDocuments($today, $days), 'count'));
        }

        $staff = $figures->staff();
        [$employed, $bindings] = Workforce::employedSql($today);
        $ids = $staff->whereRaw($employed, $bindings)->where('users.is_active', true)->pluck('users.id')->map(fn ($id): int => (int) $id)->all();

        return [
            'wholeGroup' => $audience->scope->isAll(),
            'headcount' => $overview['headcount'],
            'byCountry' => $byCountry,
            'byCompany' => $byCompany,
            'monthly' => $monthly,
            'attrition' => $overview['attrition'],
            'joinersYear' => $overview['joiners_year'],
            'leaversYear' => $overview['leavers_year'],
            'leaveTaken' => $this->bars($figures->leaveTaken($today->year)),
            'expiring' => $expiring,
            'openRequisitions' => $audience->managed->isEmpty() ? null : $overview['open_requisitions'],
            'attendance' => $this->attendance($audience, $ids, $today),
        ];
    }

    /** @return array<string, mixed> */
    private function team(Audience $audience, CarbonImmutable $today): array
    {
        $team = $this->workforce->team($audience->actor, $today);
        $ids = User::query()->where('reports_to_id', $audience->actor->id)->where('is_active', true)->pluck('id')->map(fn ($id): int => (int) $id)->all();

        return [
            'wholeGroup' => false,
            'headcount' => $team['headcount'],
            'leaveTaken' => $this->bars($this->workforce->leaveTaken($today->year, $ids)),
            'onLeave' => count($team['on_leave']),
            'probations' => count($team['probations']),
            'attendance' => $this->attendance($audience, $ids, $today),
        ];
    }

    /**
     * Absence and late rates over the last thirty days for the people given: of the working days counted (present,
     * late, left early, missing a punch-out, absent or explained), the share absent without explanation and the share
     * late.
     *
     * @param  list<int>  $ids
     * @return array{from: CarbonImmutable, to: CarbonImmutable, days: int, absent: int, late: int, absent_rate: float|null, late_rate: float|null}
     */
    private function attendance(Audience $audience, array $ids, CarbonImmutable $today): array
    {
        $from = $today->subDays(self::ATTENDANCE_DAYS - 1);
        $key = 'hr-dashboard-attendance:'.$audience->actor->id.':'.$today->toDateString().':'.md5(implode(',', $ids));

        $counts = Cache::remember($key, self::ATTENDANCE_SECONDS, function () use ($ids, $from, $today): array {
            $counts = ['days' => 0, 'absent' => 0, 'late' => 0];
            $book = app(AttendanceBook::class);

            foreach (array_chunk($ids, self::PEOPLE_CHUNK) as $chunk) {
                $people = User::query()->whereIn('id', $chunk)->with('employeeProfile.grade')->get();

                foreach ($book->grid($people, $from, $today) as $days) {
                    foreach ($days as $day) {
                        if (in_array($day->status, self::COUNTED, true)) {
                            $counts['days']++;
                            $counts['absent'] += $day->status === DayStatus::ABSENT ? 1 : 0;
                            $counts['late'] += $day->status === DayStatus::LATE ? 1 : 0;
                        }
                    }
                }
            }

            return $counts;
        });

        return $counts + [
            'from' => $from,
            'to' => $today,
            'absent_rate' => $counts['days'] > 0 ? round($counts['absent'] / $counts['days'] * 100, 1) : null,
            'late_rate' => $counts['days'] > 0 ? round($counts['late'] / $counts['days'] * 100, 1) : null,
        ];
    }

    /**
     * The viewer's pinned reports, each run for them as a chart of its first groups.
     *
     * @return list<array{report: HrSavedReport, bars: list<array{label: string, value: float|int}>, measure: string, error: string|null}>
     */
    private function pinned(Audience $audience): array
    {
        $tiles = [];

        foreach (HrSavedReport::query()->where('owner_id', $audience->actor->id)->where('pinned', true)->orderBy('name')->get() as $report) {
            try {
                $definition = ReportDefinition::parse($report->definition, $this->catalogue, $audience, strict: false);

                if ($definition->groupBy === null) {
                    continue;
                }

                $result = $this->runner->run($definition, $audience, self::TILE_BARS);
                $measure = isset($result->columns['_value']) ? '_value' : '_count';
                $tiles[] = [
                    'report' => $report,
                    'bars' => array_map(fn (array $row): array => ['label' => (string) $row['_group'], 'value' => $row[$measure] ?? 0], (array) $result->rows),
                    'measure' => $result->columns[$measure]->label,
                    'error' => null,
                ];
            } catch (ReportUnavailable|ValidationException $refused) {
                $tiles[] = ['report' => $report, 'bars' => [], 'measure' => '', 'error' => $refused->getMessage()];
            }
        }

        return $tiles;
    }

    /**
     * @param  array<string, float|int>  $values
     * @return list<array{label: string, value: float|int}>
     */
    private function bars(array $values): array
    {
        return array_map(fn (string $label, float|int $value): array => ['label' => $label, 'value' => $value], array_keys($values), array_values($values));
    }
}
