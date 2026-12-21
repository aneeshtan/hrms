<?php

namespace Database\Seeders\HrmsDemo;

use App\Hr\LeaveStatus;
use App\Models\HrCompOffCredit;
use App\Models\HrHoliday;
use App\Models\HrLeaveImport;
use App\Models\HrLeaveType;
use App\Models\LeaveAdjustment;
use App\Models\LeaveRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Leave: each country's public holidays for last, this and next year, its own kinds of leave, thirteen months of
 * requests in every status (with some people away today and this week, and requests waiting for the personas to
 * decide), carried-forward days, comp-off credits and the import of the leave taken before the system went live.
 */
final class LeavePart
{
    /** @var array<string, array<string, true>> Holiday dates by country. */
    private array $holidays = [];

    /** @var array<int, list<array{0: string, 1: string}>> Each person's booked ranges, so requests never overlap. */
    private array $booked = [];

    /** @var list<array<string, mixed>> */
    private array $requests = [];

    public function __construct(private readonly Demo $demo) {}

    public function run(): void
    {
        $this->holidays();
        $this->types();
        $this->personas();
        $this->waiting();
        $this->awayNow();
        $this->history();
        $this->write();
        $this->adjustments();
        $this->compOff();
    }

    private function holidays(): void
    {
        $demo = $this->demo;
        DB::table('hr_holidays')->delete();
        $rows = [];

        foreach (['AE', 'SA', 'GB', 'IN', 'SG', 'DE'] as $country) {
            foreach ([$demo->today->year - 1, $demo->today->year, $demo->today->year + 1] as $year) {
                foreach (Holidays::of($country, $year) as $date => $name) {
                    $this->holidays[$country][$date] = true;
                    $rows[] = $demo->row(HrHoliday::class, ['country' => $country, 'date' => $date, 'name' => $name, 'status' => HrHoliday::CONFIRMED]);
                }
            }
        }

        $demo->insert('hr_holidays', $rows);
    }

    /** Kinds of leave by country: statutory annual leave, and the kinds each country adds. */
    private function types(): void
    {
        $types = [
            ['annual', 'Annual leave', 'AE', 22, 'full', true, null, null, null],
            ['annual', 'Annual leave', 'SA', 21, 'full', true, null, null, null],
            ['annual', 'Annual leave', 'GB', 25, 'full', true, null, null, null],
            ['annual', 'Annual leave', 'IN', 18, 'full', true, null, null, null],
            ['annual', 'Annual leave', 'SG', 14, 'full', true, null, null, null],
            ['annual', 'Annual leave', 'DE', 28, 'full', true, null, null, null],
            ['maternity', 'Maternity leave', 'AE', 60, 'full', false, 'female', null, 'calendar'],
            ['hajj', 'Hajj leave', 'AE', 30, 'unpaid', false, null, 12, 'calendar'],
            ['bereavement', 'Bereavement leave', 'AE', 5, 'full', false, null, null, null],
            ['maternity', 'Maternity leave', 'SA', 84, 'full', false, 'female', null, 'calendar'],
            ['hajj', 'Hajj leave', 'SA', 10, 'full', false, null, 24, null],
            ['marriage', 'Marriage leave', 'SA', 5, 'full', false, null, null, null],
            ['paternity', 'Paternity leave', 'GB', 10, 'full', false, 'male', 6, null],
            ['compassionate', 'Compassionate leave', 'GB', 5, 'full', false, null, null, null],
            ['casual', 'Casual leave', 'IN', 12, 'full', true, null, null, null],
            ['maternity', 'Maternity leave', 'IN', 182, 'full', false, 'female', 3, 'calendar'],
            ['childcare', 'Childcare leave', 'SG', 6, 'full', true, null, 3, null],
            ['maternity', 'Maternity leave', 'SG', 112, 'full', false, 'female', 3, 'calendar'],
            ['special', 'Special leave', 'DE', 3, 'full', false, null, null, null],
            ['maternity', 'Maternity protection leave', 'DE', 98, 'full', false, 'female', null, 'calendar'],
        ];
        $rows = [];

        foreach ($types as [$key, $label, $country, $allowance, $paid, $balance, $gender, $service, $counting]) {
            $rows[] = $this->demo->row(HrLeaveType::class, [
                'key' => $key, 'label' => $label, 'country' => $country, 'company_id' => null, 'counting' => $counting ?? 'inherit',
                'allowance_days' => $allowance, 'paid' => $paid, 'needs_balance' => $balance, 'gender' => $gender,
                'min_service_months' => $service, 'max_days' => null, 'needs_attachment' => $key === 'maternity',
                'attachment_over_days' => null, 'half_day_allowed' => ! in_array($key, ['maternity', 'hajj'], true),
                'status' => HrLeaveType::CONFIRMED, 'is_active' => true,
            ], $this->demo->today->subYear()->startOfYear()->format('Y-m-d 10:00:00'));
        }

        $this->demo->insert('hr_leave_types', $rows);
    }

    /** About two requests a person over the last thirteen months and the next two. */
    private function history(): void
    {
        $demo = $this->demo;
        $from = $demo->today->subMonths(13)->startOfMonth();
        $local = ['IN' => 'casual', 'SG' => 'childcare', 'GB' => 'compassionate', 'DE' => 'special', 'SA' => 'marriage', 'AE' => 'bereavement'];

        foreach ($demo->people as $person) {
            if ($person['type'] === 'consultant' || $person['level'] === 'ceo') {
                continue;
            }

            $start = $person['joined']->addMonths(3)->max($from);
            $end = ($person['left'] ?? $demo->today->addDays(60))->min($demo->today->addDays(60));

            if ($start->greaterThanOrEqualTo($end)) {
                continue;
            }

            $annual = (int) $demo->weighted([0 => 14, 1 => 34, 2 => 36, 3 => 16]);

            for ($i = 0; $i < $annual; $i++) {
                $length = (int) $demo->weighted([1 => 18, 2 => 12, 3 => 14, 4 => 10, 5 => 18, 8 => 10, 10 => 12, 15 => 6]);
                $this->propose($person, 'annual', $start, $end, $length, $length === 1 && $demo->chance(0.2));
            }

            $sick = (int) $demo->weighted([0 => 56, 1 => 30, 2 => 14]);

            for ($i = 0; $i < $sick; $i++) {
                $this->propose($person, 'sick', $start, $end->min($demo->today), (int) $demo->weighted([1 => 50, 2 => 30, 3 => 15, 5 => 5]), $demo->chance(0.1));
            }

            if ($demo->chance(0.12) && isset($local[$person['country']])) {
                $key = $local[$person['country']];
                $this->propose($person, $key, $start, $end, $key === 'casual' ? $demo->rand(1, 2) : $demo->rand(2, 3), false);
            }

            if ($demo->chance(0.03)) {
                $this->propose($person, $demo->pick(['unpaid', 'other']), $start, $end, $demo->rand(1, 5), false);
            }

            if ($person['gender'] === 'female' && $person['type'] !== 'labour' && $demo->chance(0.015)) {
                $this->propose($person, 'maternity', $start, $end, 0, false);
            }
        }
    }

    /** People away today, and more later this week, so the calendar and the home page show who is out. */
    private function awayNow(): void
    {
        $demo = $this->demo;
        $people = array_filter($demo->active(), fn (array $person): bool => $person['type'] !== 'consultant' && $person['level'] !== 'ceo' && $person['persona'] === null);
        $keys = array_keys($people);
        $demo->shuffle($keys);
        $today = $demo->today;
        $weekEnd = $today->addDays(7 - $today->dayOfWeekIso);

        foreach (array_slice($keys, 0, $demo->scaled(70, 4)) as $id) {
            $from = $today->subDays($demo->rand(0, 3));
            $this->add($demo->people[$id], $demo->chance(0.85) ? 'annual' : 'sick', $from, $from->addDays($demo->rand(3, 9)), false, LeaveStatus::Approved);
        }

        foreach (array_slice($keys, $demo->scaled(70, 4), $demo->scaled(50, 3)) as $id) {
            $from = $today->addDays($demo->rand(1, 6))->min($weekEnd->addDays(2));
            $this->add($demo->people[$id], 'annual', $from, $from->addDays($demo->rand(0, 4)), false, LeaveStatus::Approved);
        }
    }

    /** The personas' own leave: some taken, some booked, and the employee's next request waiting for their manager. */
    private function personas(): void
    {
        $demo = $this->demo;
        $today = $demo->today;
        $employee = $demo->people[$demo->personas['employee']];
        $manager = $demo->people[$demo->personas['manager']];

        $this->add($employee, 'annual', $today->subMonths(4)->startOfWeek(), $today->subMonths(4)->startOfWeek()->addDays(4), false, LeaveStatus::Approved);
        $this->add($employee, 'sick', $today->subMonths(2)->startOfWeek()->addDay(), $today->subMonths(2)->startOfWeek()->addDay(), false, LeaveStatus::Approved);
        $this->add($employee, 'annual', $today->addWeeks(3)->startOfWeek(), $today->addWeeks(3)->startOfWeek()->addDays(4), false, LeaveStatus::Pending);
        $this->add($manager, 'annual', $today->addWeeks(6)->startOfWeek(), $today->addWeeks(6)->startOfWeek()->addDays(4), false, LeaveStatus::Approved);
        $this->add($manager, 'annual', $today->subMonths(5)->startOfWeek(), $today->subMonths(5)->startOfWeek()->addDays(9), false, LeaveStatus::Approved);

        foreach (['chief', 'country', 'company', 'viewer', 'admin'] as $key) {
            $person = $demo->people[$demo->personas[$key]];
            $from = $today->subMonths($demo->rand(2, 8))->startOfWeek();
            $this->add($person, 'annual', $from, $from->addDays($demo->rand(2, 7)), false, LeaveStatus::Approved);
        }
    }

    /**
     * Requests waiting today: several for the line manager persona, some for HR (people whose manager has left), and
     * the rest across the group, so every HR persona has some in their scope.
     */
    private function waiting(): void
    {
        $demo = $this->demo;
        $sara = $demo->personas['manager'];
        $daniel = $demo->personas['employee'];
        $pending = [];

        foreach ($demo->active() as $person) {
            if ($person['manager'] === $sara && $person['id'] !== $daniel) {
                $pending[] = $person;
            }
        }

        $pending = array_slice($pending, 0, 4);

        foreach ($demo->active() as $person) {
            if ($person['manager'] !== null && ! $demo->people[$person['manager']]['active']) {
                $pending[] = $person;
            }
        }

        $target = $demo->scaled(40, 12);
        $byCountry = ['AE' => 0.35, 'SA' => 0.2, 'GB' => 0.12, 'IN' => 0.15, 'SG' => 0.08, 'DE' => 0.1];
        $others = array_filter($demo->active(), fn (array $person): bool => $person['persona'] === null && $person['type'] !== 'consultant' && $person['level'] !== 'ceo');

        foreach ($byCountry as $country => $share) {
            $inCountry = array_filter($others, fn (array $person): bool => $person['country'] === $country);
            $pending = [...$pending, ...$demo->sample($inCountry, max(1, (int) round(($target - 7) * $share)))];
        }

        foreach ($pending as $person) {
            $from = $demo->today->addDays($demo->rand(3, 45));
            $type = $demo->chance(0.85) ? 'annual' : ($person['country'] === 'IN' ? 'casual' : 'unpaid');
            $this->add($person, $type, $from, $from->addDays($demo->rand(0, 6)), false, LeaveStatus::Pending);
        }
    }

    /**
     * Proposes a request of $length working days (0 for a kind counted in calendar weeks) starting on a random working
     * day between $from and $to; past requests are mostly approved, future ones approved or still waiting.
     *
     * @param  array<string, mixed>  $person
     */
    private function propose(array $person, string $type, CarbonImmutable $from, CarbonImmutable $to, int $length, bool $halfDay): void
    {
        $demo = $this->demo;
        $span = (int) $from->diffInDays($to);

        if ($span < 1) {
            return;
        }

        $start = $from->addDays($demo->rand(0, $span));
        $pattern = $demo->companies[$person['unit']]['pattern'];

        while (! Demo::isWorkingDay($start, $pattern)) {
            $start = $start->addDay();
        }

        if ($length === 0) {
            $end = $start->addWeeks(8)->subDay();
        } else {
            $end = $start;

            for ($counted = 1; $counted < $length; $end = $end->addDay()) {
                if (Demo::isWorkingDay($end->addDay(), $pattern)) {
                    $counted++;
                }
            }
        }

        $future = $start->greaterThan($demo->today);
        $roll = $demo->rand(1, 100);
        $status = match (true) {
            $future => $roll <= 92 ? LeaveStatus::Approved : LeaveStatus::Cancelled,
            $type === 'sick' => $roll <= 97 ? LeaveStatus::Approved : LeaveStatus::Cancelled,
            default => $roll <= 87 ? LeaveStatus::Approved : ($roll <= 92 ? LeaveStatus::Declined : LeaveStatus::Cancelled),
        };

        $this->add($person, $type, $start, $end, $halfDay && $length === 1, $status);
    }

    /** @param  array<string, mixed>  $person */
    private function add(array $person, string $type, CarbonImmutable $start, CarbonImmutable $end, bool $halfDay, LeaveStatus $status): void
    {
        $demo = $this->demo;

        foreach ($this->booked[$person['id']] ?? [] as [$bookedFrom, $bookedTo]) {
            if ($start->toDateString() <= $bookedTo && $end->toDateString() >= $bookedFrom) {
                return;
            }
        }

        $company = $demo->companies[$person['unit']];
        $days = $type === 'maternity' || ($type === 'hajj' && $person['country'] === 'AE')
            ? (float) ($start->diffInDays($end) + 1)
            : Demo::workingDays($start, $end, $company['pattern'], $this->holidays[$person['country']] ?? []);

        if ($days <= 0) {
            return;
        }

        $this->booked[$person['id']][] = [$start->toDateString(), $end->toDateString()];
        $asked = $type === 'sick' ? $start->addDays($demo->rand(0, 1)) : $start->subDays($demo->rand(4, 40));
        $asked = $asked->min($demo->today);
        $decider = $this->decider($person);
        $decided = $status === LeaveStatus::Pending || $status === LeaveStatus::Cancelled && $demo->chance(0.5) ? null : $asked->addDays($demo->rand(0, 2))->min($demo->today);

        $this->requests[] = [
            'user_id' => $person['id'],
            'requested_by' => null,
            'type' => $type,
            'starts_on' => $start->toDateString(),
            'ends_on' => $end->toDateString(),
            'half_day' => $halfDay,
            'days' => $halfDay ? 0.5 : $days,
            'reason' => match ($type) {
                'sick' => $demo->pick(['Flu', 'Fever', 'Doctor\'s appointment', 'Back pain', 'Migraine', null]),
                'annual' => $demo->pick(['Family holiday', 'Travelling home', 'Personal', 'Wedding in the family', 'Rest', null, null]),
                default => null,
            },
            'status' => $status,
            'decided_by' => $decided === null ? null : $decider,
            'decided_at' => $decided === null ? null : $demo->at($decided),
            'decision_note' => $status === LeaveStatus::Declined ? $demo->pick(['Too many of the team away that week.', 'Busy period, please choose other dates.', 'Clashes with the year-end close.']) : null,
            'created_at' => $demo->at($asked),
        ];
    }

    /** @param  array<string, mixed>  $person */
    private function decider(array $person): int
    {
        $manager = $person['manager'] === null ? null : $this->demo->people[$person['manager']];

        return $manager !== null && $manager['active'] ? $manager['id'] : ($this->demo->hrFor[$person['company']] ?? $this->demo->personas['chief']);
    }

    /** Writes the requests; those that started before the system went live came in with the import of past leave. */
    private function write(): void
    {
        $demo = $this->demo;
        $liveFrom = $demo->today->subMonths(11)->startOfMonth()->toDateString();
        $importedAt = $demo->at($demo->today->subMonths(11)->startOfMonth()->subDays(3), 11);
        $imported = array_filter($this->requests, fn (array $request): bool => $request['starts_on'] < $liveFrom && $request['status'] === LeaveStatus::Approved);
        $importId = $demo->insertGetId('hr_leave_imports', $demo->row(HrLeaveImport::class, [
            'imported_by' => $demo->personas['chief'], 'requests' => count($imported), 'people' => count(array_unique(array_column($imported, 'user_id'))),
            'days' => array_sum(array_column($imported, 'days')), 'file_name' => 'past-leave-'.$demo->today->subYear()->year.'.csv',
        ], $importedAt));
        $rows = [];

        usort($this->requests, fn (array $a, array $b): int => $a['created_at'] <=> $b['created_at']);

        foreach ($this->requests as $request) {
            $isImported = $request['starts_on'] < $liveFrom && $request['status'] === LeaveStatus::Approved;
            $createdAt = $isImported ? $importedAt : $request['created_at'];
            unset($request['created_at']);
            $rows[] = $demo->row(LeaveRequest::class, [
                ...$request,
                'decided_by' => $isImported ? $demo->personas['chief'] : $request['decided_by'],
                'decided_at' => $isImported ? $importedAt : $request['decided_at'],
                'leave_import_id' => $isImported ? $importId : null,
            ], $createdAt);
        }

        $demo->insert('leave_requests', $rows);
    }

    /** Days carried over from last year (a few still waiting for HR) and the odd manual correction. */
    private function adjustments(): void
    {
        $demo = $this->demo;
        $year = $demo->today->year;
        $rows = [];

        foreach ($demo->active() as $person) {
            if ($person['type'] === 'consultant' || $person['joined']->year >= $year) {
                continue;
            }

            if ($demo->chance(0.35)) {
                $waiting = $demo->chance(0.06);
                $rows[] = $demo->row(LeaveAdjustment::class, [
                    'user_id' => $person['id'], 'year' => $year, 'type' => 'annual', 'kind' => LeaveAdjustment::KIND_CARRY,
                    'days' => (float) $demo->rand(1, 10), 'note' => 'Carried forward from '.($year - 1),
                    'created_by' => $demo->personas['chief'], 'status' => $waiting ? LeaveAdjustment::PENDING : LeaveAdjustment::APPROVED,
                ], $demo->at(CarbonImmutable::create($year, 1, 2)));
            }

            if ($demo->chance(0.03)) {
                $rows[] = $demo->row(LeaveAdjustment::class, [
                    'user_id' => $person['id'], 'year' => $year, 'type' => 'annual', 'kind' => LeaveAdjustment::KIND_MANUAL,
                    'days' => (float) $demo->pick([1, 1, 2, -1]), 'note' => $demo->pick(['Worked on a public holiday', 'Correction of last year\'s balance', 'Long-service day']),
                    'created_by' => $this->decider($person), 'status' => LeaveAdjustment::APPROVED,
                ], $demo->at($demo->today->subDays($demo->rand(5, 200))->max(CarbonImmutable::create($year, 1, 3))));
            }
        }

        $demo->insert('leave_adjustments', $rows);
    }

    /** Days off earned by working a weekend or holiday, for shop-floor and site teams. */
    private function compOff(): void
    {
        $demo = $this->demo;
        $labour = array_filter($demo->active(), fn (array $person): bool => $person['type'] === 'labour' || $person['dept'] === 'Operations' && $person['country'] === 'AE');
        $rows = [];

        foreach ($demo->sample($labour, $demo->scaled(30, 3)) as $index => $person) {
            $worked = $demo->today->subDays($demo->rand(3, 80));
            $status = $index < 4 ? HrCompOffCredit::PENDING : ($demo->chance(0.9) ? HrCompOffCredit::APPROVED : HrCompOffCredit::DECLINED);
            $rows[] = $demo->row(HrCompOffCredit::class, [
                'user_id' => $person['id'], 'worked_on' => $worked->toDateString(), 'days' => $demo->chance(0.8) ? 1.0 : 0.5,
                'reason' => $demo->pick(['Stock count over the weekend', 'Emergency call-out on a public holiday', 'Site shutdown work', 'Covered a weekend shift']),
                'status' => $status, 'expires_on' => $worked->addMonths(3)->toDateString(),
                'decided_by' => $status === HrCompOffCredit::PENDING ? null : $this->decider($person),
                'decided_at' => $status === HrCompOffCredit::PENDING ? null : $demo->at($worked->addDays(2)->min($demo->today)),
                'decision_note' => null,
            ], $demo->at($worked->addDay()->min($demo->today)));
        }

        $demo->insert('hr_comp_off_credits', $rows);
    }
}
