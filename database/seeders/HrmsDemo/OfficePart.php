<?php

namespace Database\Seeders\HrmsDemo;

use App\Hr\Attendance\AttendanceSettings;
use App\Hr\LeaveStatus;
use App\Hr\Office\SiteFloor;
use App\Models\HrAttendanceDay;
use App\Models\HrAttendanceImport;
use App\Models\HrTravelRequest;
use Illuminate\Support\Facades\DB;

/**
 * The Live office: a saved floor plan, with people at their desks, for the head office and three other sites, and the
 * door scans of the day the demo is built, so Today has a floor that fills up through the morning and empties in the
 * evening. Scans are stored for the whole day; the page counts only those up to the site's own time, so opening the
 * demo at seven shows an empty office and at ten a full one. On a weekend or a public holiday of the site only a few
 * people come in, late in the morning. Two people at the head office are away on a booked trip, and the people on
 * approved leave today (LeavePart) stay away.
 */
final class OfficePart
{
    /** @var list<string> */
    public array $skipped = [];

    /** @var list<string> The head office first: it has the scanner history and the most people. The holding company is where the group's own HR sits, so it is the first office they open. */
    private const SITES = ['MGT', 'HOLD', 'MSA', 'MUK', 'MTI'];

    public function __construct(private readonly Demo $demo) {}

    public function run(): void
    {
        $demo = $this->demo;
        $nextId = (int) DB::table('office_layouts')->max('id') + 1;
        $away = $this->awayToday();
        $layouts = [];
        $scans = [];

        foreach (self::SITES as $code) {
            if (! isset($demo->codes[$code])) {
                $this->skipped[] = "Live office: no {$code} in the demo group.";

                continue;
            }

            $siteId = $demo->codes[$code];
            $seated = $this->seatingOrder($siteId);

            if ($seated === []) {
                continue;
            }

            if ($code === 'MGT') {
                $away += $this->trips($seated, $away);
            }

            $items = SiteFloor::seated(SiteFloor::starterItems(count($seated)), $seated);
            $layouts[] = [
                'id' => $nextId++, 'company_id' => $siteId, 'items' => json_encode($items, JSON_UNESCAPED_SLASHES), 'version' => 1,
                'updated_by' => $demo->personas['chief'], 'created_at' => $demo->at($demo->today->subDays(20), 10), 'updated_at' => $demo->at($demo->today->subDays(20), 10),
            ];
            $onDesks = array_values(array_filter(array_column($items, 'user_id')));
            $scans = [...$scans, ...$this->scans($siteId, $code, $onDesks, $away)];
        }

        $demo->insert('office_layouts', $layouts);
        $demo->insert('hr_attendance_days', $scans);
    }

    /**
     * The people of a site in the order they are seated: at the head office those with a scanner record first, so the
     * desks on the floor are the ones the door scanner knows, then everyone by department and name, up to the seats
     * the floor has.
     *
     * @return list<int>
     */
    private function seatingOrder(int $siteId): array
    {
        $people = app(SiteFloor::class)->membersQuery($siteId)
            ->leftJoin('employee_profiles as office_profile', 'office_profile.user_id', '=', 'users.id')
            ->orderByRaw('office_profile.scanner_user_id is null')
            ->orderBy('users.department_id')
            ->orderBy('users.name')
            ->limit(SiteFloor::capacity())
            ->pluck('users.id')
            ->all();

        return array_map(intval(...), $people);
    }

    /**
     * Who is away today on approved leave, by user id.
     *
     * @return array<int, true>
     */
    private function awayToday(): array
    {
        $today = $this->demo->today->toDateString();

        return array_fill_keys(DB::table('leave_requests')
            ->where('status', LeaveStatus::Approved->value)
            ->where('starts_on', '<=', $today)
            ->where('ends_on', '>=', $today)
            ->pluck('user_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all(), true);
    }

    /**
     * Two people of the head office on a booked trip that covers today, so the floor shows someone travelling.
     *
     * @param  list<int>  $seated
     * @param  array<int, true>  $away
     * @return array<int, true>
     */
    private function trips(array $seated, array $away): array
    {
        $demo = $this->demo;
        $candidates = array_values(array_filter($seated, fn (int $id): bool => ! isset($away[$id]) && ($demo->people[$id]['persona'] ?? null) === null));
        $travellers = array_slice($candidates, 5, 2);
        $rows = [];
        $trips = [['Supplier audit', 'Abu Dhabi', 'AE', false], ['Regional sales conference', 'Muscat', 'OM', true]];

        foreach ($travellers as $index => $id) {
            [$purpose, $city, $country, $international] = $trips[$index];
            $start = $demo->today->subDay();
            $booker = $demo->hrFor[$demo->people[$id]['company']] ?? $demo->personas['chief'];
            $rows[] = $demo->row(HrTravelRequest::class, [
                'user_id' => $id, 'purpose' => $purpose, 'city' => $city, 'country' => $country, 'is_international' => $international,
                'starts_on' => $start->toDateString(), 'ends_on' => $start->addDays(3)->toDateString(), 'travel_class' => 'economy', 'hotel_nights' => 3,
                'advance_currency' => $demo->companies[$demo->people[$id]['unit']]['currency'], 'status' => HrTravelRequest::BOOKED,
                'submitted_at' => $demo->at($start->subDays(9)), 'manager_approved_by' => $demo->people[$id]['manager'], 'manager_approved_at' => $demo->at($start->subDays(8)),
                'booked_by' => $booker, 'booked_at' => $demo->at($start->subDays(6)), 'flight_reference' => strtoupper($demo->code(6)), 'hotel_reference' => 'HTL-'.$demo->rand(100000, 999999),
                'is_urgent' => false, 'class_above_entitlement' => false,
            ], $demo->at($start->subDays(9)));
        }

        $demo->insert('hr_travel_requests', $rows);

        return array_fill_keys($travellers, true);
    }

    /**
     * Today's door scans for the people seated at a site: on a working day most in by the start, some late, a few not
     * in at all; on a weekend or public holiday a handful in for a few hours. At the head office the scans use the
     * scanner IDs its history uses; elsewhere the employee number stands in for one.
     *
     * @param  list<int>  $people
     * @param  array<int, true>  $away
     * @return list<array<string, mixed>>
     */
    private function scans(int $siteId, string $code, array $people, array $away): array
    {
        $demo = $this->demo;
        $today = $demo->today;
        $company = $demo->companies[$siteId];
        $holidays = Holidays::of($company['country'], $today->year);
        $working = Demo::isWorkingDay($today, $company['pattern']) && ! isset($holidays[$today->toDateString()]);
        $hours = app(AttendanceSettings::class)->hoursFor($siteId);
        $start = $this->minutes($hours['start']);
        $grace = (int) $hours['grace'];
        $length = max(60, $this->minutes($hours['end']) - $start);
        $profiles = DB::table('employee_profiles')->whereIn('user_id', $people)->get(['user_id', 'scanner_user_id', 'employee_no'])->keyBy('user_id');
        $present = array_values(array_filter($people, fn (int $id): bool => ! isset($away[$id]) && $demo->people[$id]['joined']->lessThanOrEqualTo($today)));

        if (! $working) {
            $present = $demo->sample($present, min(count($present), max(2, intdiv(count($present), 25))));
        }

        $rows = [];

        foreach ($present as $id) {
            $roll = $demo->rand(1, 100);

            if ($working && $roll <= 4) {
                continue;
            }

            if ($working) {
                $late = $roll <= 14 || $demo->people[$id]['persona'] === 'employee';
                $in = $late ? $start + $grace + $demo->rand(1, 55) : $start - $demo->rand(5, 45) + $demo->rand(0, $grace);
                $out = $in + $length + $demo->rand(-25, 80);
            } else {
                $in = 10 * 60 + $demo->rand(0, 90);
                $out = $in + $demo->rand(150, 300);
            }

            $profile = $profiles[$id] ?? null;
            $scanner = $code === 'MGT' && $profile?->scanner_user_id !== null ? (string) $profile->scanner_user_id : 'S'.($profile?->employee_no ?? $id);
            $rows[] = $demo->row(HrAttendanceDay::class, [
                'user_id' => $id, 'scanner_user_id' => $scanner, 'work_date' => $today->toDateString(),
                'first_in' => $this->clock($in), 'last_out' => $this->clock(min($out, 23 * 60 + 50)),
                'regular_minutes' => 0, 'overtime_minutes' => 0, 'total_minutes' => 0, 'scanner_exceptions' => null, 'scanner_leave' => null,
                'source' => HrAttendanceImport::API, 'imported_at' => $demo->at($today, 6), 'import_id' => null,
            ], $demo->at($today, 6));
        }

        return $rows;
    }

    private function minutes(string $clock): int
    {
        [$hours, $minutes] = array_map(intval(...), explode(':', $clock) + [1 => 0]);

        return $hours * 60 + $minutes;
    }

    private function clock(int $minutes): string
    {
        return sprintf('%02d:%02d:%02d', intdiv($minutes, 60), $minutes % 60, $minutes * 7 % 60);
    }
}
