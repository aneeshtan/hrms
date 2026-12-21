<?php

namespace App\Hr\Shifts;

use App\Hr\Attendance\AttendanceSettings;
use App\Models\HrRosterDay;
use App\Models\HrRosterPattern;
use App\Models\HrShift;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The one place that says which hours a person works on a day. In order: a published one-off day of their roster (a
 * shift or a day off); else the weekday of their latest published weekly pattern starting on or before the day; else
 * the office hours of their company, the "general" shift, exactly as before rosters existed. Drafts never count.
 *
 * A punch belongs to the day its shift started: on a night shift that ends the next morning, a punch up to two hours
 * after the end, or up to six hours after it while still well before the day's own start, is the shift's day.
 */
final class ShiftFor
{
    /** @var array<int, HrShift|null> */
    private array $shifts = [];

    public function __construct(private readonly AttendanceSettings $settings) {}

    /** Drops what this instance remembers. */
    public function forget(): void
    {
        $this->shifts = [];
        $this->settings->forget();
    }

    /** The hours of one person on one day. Needs employeeProfile loaded. */
    public function day(User $person, CarbonImmutable $date): ShiftDay
    {
        $date = CarbonImmutable::parse($date->toDateString(), 'UTC');

        return $this->forPeople(collect([$person]), $date, $date)[$person->id][$date->toDateString()];
    }

    /**
     * The hours of each person on each day of a run of days, both ends included, read in three queries.
     *
     * @param  Collection<int, User>  $people  With employeeProfile loaded.
     * @return array<int, array<string, ShiftDay>> By user id, then by Y-m-d.
     */
    public function forPeople(Collection $people, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $ids = $people->pluck('id')->all();
        $range = [$from->toDateString(), $to->toDateString()];

        $patterns = $ids === [] ? collect() : HrRosterPattern::query()
            ->whereIn('user_id', $ids)
            ->whereNotNull('published_at')
            ->whereDate('starts_on', '<=', $range[1])
            ->orderByDesc('starts_on')
            ->orderByDesc('id')
            ->get()
            ->groupBy('user_id');

        $days = $ids === [] ? collect() : HrRosterDay::query()
            ->whereIn('user_id', $ids)
            ->whereNotNull('published')
            ->whereDate('work_date', '>=', $range[0])
            ->whereDate('work_date', '<=', $range[1])
            ->get()
            ->keyBy(fn (HrRosterDay $day): string => $day->user_id.'|'.$day->work_date->toDateString());

        $this->loadShifts([
            ...$days->pluck('published')->all(),
            ...$patterns->flatten()->flatMap(fn (HrRosterPattern $pattern): array => array_values((array) $pattern->week))->all(),
        ]);

        $result = [];

        foreach ($people as $person) {
            $hours = $this->settings->hoursOf($person);
            $own = $patterns->get($person->id, collect());

            for ($date = $from; $date->lessThanOrEqualTo($to); $date = $date->addDay()) {
                $key = $date->toDateString();
                $set = $days->get($person->id.'|'.$key)?->published;
                $source = ShiftDay::FROM_DAY;

                if ($set === null) {
                    $pattern = $own->first(fn (HrRosterPattern $candidate): bool => $candidate->starts_on->toDateString() <= $key);
                    $set = $pattern?->for($date->isoWeekday());
                    $source = ShiftDay::FROM_PATTERN;
                }

                $result[$person->id][$key] = $this->resolve($set, $source, $hours);
            }
        }

        return $result;
    }

    /**
     * The day a punch at a local moment belongs to: the day before when it falls within a night shift that started
     * then (or up to six hours after its end), else the calendar day.
     */
    public function workDateOf(User $person, CarbonImmutable $local): CarbonImmutable
    {
        $today = CarbonImmutable::parse($local->toDateString(), 'UTC');
        $yesterday = $today->subDay();
        $both = $this->forPeople(collect([$person]), $yesterday, $today)[$person->id];
        $previous = $both[$yesterday->toDateString()];

        if ($previous->kind === ShiftDay::SHIFT && $previous->crossesMidnight()) {
            $minute = $local->hour * 60 + $local->minute;
            $end = ShiftDay::minuteOf($previous->end);
            $todayStart = $both[$today->toDateString()]->startMinute();

            if ($minute <= $end + ShiftDay::AFTER_END_MINUTES && ($minute <= $end + 120 || $minute < $todayStart - 60)) {
                return $yesterday;
            }
        }

        return $today;
    }

    /**
     * Active shifts of the given companies, by company id.
     *
     * @param  list<int>  $companyIds
     * @return Collection<int, Collection<int, HrShift>>
     */
    public function shiftsOf(array $companyIds): Collection
    {
        return HrShift::query()->whereIn('company_id', $companyIds)->where('is_active', true)->orderBy('starts_at')->orderBy('name')->get()->groupBy('company_id');
    }

    /** @param  array{start: string, end: string, grace: int}  $hours */
    private function resolve(?string $set, string $source, array $hours): ShiftDay
    {
        if ($set === HrRosterDay::OFF) {
            return ShiftDay::off($hours['start'], $hours['end'], $hours['grace'], $source);
        }

        $shift = $set === null || ! ctype_digit($set) ? null : ($this->shifts[(int) $set] ?? null);

        return $shift === null ? ShiftDay::general($hours['start'], $hours['end'], $hours['grace']) : ShiftDay::ofShift($shift, $source);
    }

    /** @param  list<mixed>  $values */
    private function loadShifts(array $values): void
    {
        $wanted = array_values(array_diff(
            array_unique(array_map('intval', array_filter($values, fn (mixed $value): bool => is_string($value) && ctype_digit($value) || is_int($value)))),
            array_keys($this->shifts),
        ));

        if ($wanted === []) {
            return;
        }

        $found = HrShift::query()->whereIn('id', $wanted)->get()->keyBy('id');

        foreach ($wanted as $id) {
            $this->shifts[$id] = $found->get($id);
        }
    }
}
