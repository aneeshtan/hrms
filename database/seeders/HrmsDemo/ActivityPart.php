<?php

namespace Database\Seeders\HrmsDemo;

use App\Hr\ChecklistKind;
use App\Hr\Checklists;
use App\Hr\Exits\Settlements;
use App\Models\EmployeeChangeRequest;
use App\Models\EmployeeMovement;
use App\Models\EmployeePay;
use App\Models\EmployeeTask;
use App\Models\HrAttendanceDay;
use App\Models\HrAttendanceExplanation;
use App\Models\HrAttendanceImport;
use App\Models\HrSeparation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What happens to people over a year: door attendance at the Dubai head office, promotions, transfers and pay
 * changes, details people asked HR to change, and the people who left or are working their notice, with their
 * checklists and settlements.
 */
final class ActivityPart
{
    /** @var list<string> Steps the seeder could not take through a service, with the reason. */
    public array $skipped = [];

    public function __construct(private readonly Demo $demo) {}

    public function run(): void
    {
        $this->attendance();
        $this->movements();
        $this->changeRequests();
        $this->leavers();
        $this->notice();
        $this->onboarding();
        $this->settlements();
    }

    /**
     * The last thirty working days at the Dubai head office for about 120 people: one scanner file a day, some late
     * arrivals, early departures and missed punches, and explanations, a few of them still waiting.
     */
    private function attendance(): void
    {
        $demo = $this->demo;
        $office = $demo->codes['MGT'];
        $people = array_filter($demo->active(), fn (array $person): bool => $person['unit'] === $office && $person['type'] !== 'consultant');
        $chosen = array_filter($people, fn (array $person): bool => $person['persona'] !== null);
        $rest = array_filter($people, fn (array $person): bool => $person['persona'] === null);
        $chosen += array_column($demo->sample($rest, max(0, min(count($rest), $demo->scaled(120, 20) - count($chosen)))), null, 'id');
        $ids = array_keys($chosen);

        $profiles = DB::table('employee_profiles')->whereIn('user_id', $ids)->pluck('employee_no', 'user_id')->all();

        foreach ($profiles as $userId => $number) {
            DB::table('employee_profiles')->where('user_id', $userId)->update(['scanner_user_id' => (string) (int) substr((string) $number, 3)]);
        }

        $away = [];

        foreach (DB::table('leave_requests')->whereIn('user_id', $ids)->where('status', 'approved')->where('ends_on', '>=', $demo->today->subDays(50)->toDateString())->get(['user_id', 'starts_on', 'ends_on']) as $leave) {
            for ($day = CarbonImmutable::parse($leave->starts_on); $day->lessThanOrEqualTo(CarbonImmutable::parse($leave->ends_on)); $day = $day->addDay()) {
                $away[$leave->user_id][$day->toDateString()] = true;
            }
        }

        $holidays = array_fill_keys(array_keys(Holidays::of('AE', $demo->today->year) + Holidays::of('AE', $demo->today->year - 1)), true);
        $days = [];

        for ($day = $demo->today->subDay(); count($days) < 30; $day = $day->subDay()) {
            if (Demo::isWorkingDay($day, 'mon_fri') && ! isset($holidays[$day->toDateString()])) {
                $days[] = $day;
            }
        }

        $days = array_reverse($days);
        $uploader = $demo->personas['country'];
        $rows = [];
        $explanations = [];

        foreach ($days as $day) {
            $importedAt = $demo->at($day->addDay(), 8);
            $importId = $demo->insertGetId('hr_attendance_imports', $demo->row(HrAttendanceImport::class, [
                'user_id' => $uploader, 'source' => HrAttendanceImport::UPLOAD, 'file_name' => 'daily-report-'.$day->format('Y-m-d').'.csv',
                'rows_read' => count($ids), 'rows_created' => 0, 'rows_updated' => 0, 'rows_unchanged' => 0, 'rows_rejected' => 0,
            ], $importedAt));
            $created = 0;

            foreach ($chosen as $person) {
                if ($person['joined']->greaterThan($day) || isset($away[$person['id']][$day->toDateString()])) {
                    continue;
                }

                $roll = $demo->rand(1, 1000);

                if ($roll <= 12) {
                    if ($demo->chance(0.6)) {
                        $explanations[] = [$person, $day, 'absent', null, null];
                    }

                    continue;
                }

                $late = $roll <= 100 || $person['persona'] === 'employee' && $roll <= 160;
                $in = $late ? 8 * 60 + 46 + $demo->rand(0, 50) : 7 * 60 + 50 + $demo->rand(0, 50);
                $missingOut = $roll > 990;
                $out = $in + 9 * 60 + $demo->rand(-30, 75);
                $total = $missingOut ? null : $out - $in;
                $rows[] = $demo->row(HrAttendanceDay::class, [
                    'user_id' => $person['id'], 'scanner_user_id' => (string) (int) substr((string) $profiles[$person['id']], 3),
                    'work_date' => $day->toDateString(), 'first_in' => $this->clock($in), 'last_out' => $missingOut ? null : $this->clock($out),
                    'regular_minutes' => $total === null ? 0 : min($total, 540), 'overtime_minutes' => $total === null ? 0 : max(0, $total - 540),
                    'total_minutes' => $total ?? 0, 'scanner_exceptions' => $missingOut ? 'Missing check-out' : null, 'scanner_leave' => null,
                    'source' => HrAttendanceImport::UPLOAD, 'imported_at' => $importedAt, 'import_id' => $importId,
                ], $importedAt);
                $created++;

                if ($late && $demo->chance(0.3)) {
                    $explanations[] = [$person, $day, 'late', null, null];
                } elseif ($missingOut && $demo->chance(0.7)) {
                    $explanations[] = [$person, $day, 'missing_out', $this->clock($in), $this->clock($in + 540)];
                }
            }

            DB::table('hr_attendance_imports')->where('id', $importId)->update(['rows_created' => $created, 'rows_rejected' => count($ids) - $created]);
        }

        $demo->insert('hr_attendance_days', $rows);
        $reasons = [
            'late' => ['Traffic on Sheikh Zayed Road after an accident', 'School run took longer than usual', 'Metro delay on the red line', 'Doctor\'s appointment in the morning', 'Car broke down on the way in'],
            'absent' => ['Was unwell, forgot to put in sick leave', 'Working at a customer site all day', 'Family emergency', 'At the visa medical centre'],
            'missing_out' => ['Forgot to punch out when leaving', 'Scanner was not working when I left', 'Left with the team for a customer visit'],
        ];
        $explanationRows = [];

        foreach ($explanations as $index => [$person, $day, $status, $correctedIn, $correctedOut]) {
            $recent = $day->greaterThan($demo->today->subDays(8));
            $state = $recent && $index % 2 === 0 ? HrAttendanceExplanation::PENDING : ($demo->chance(0.85) ? HrAttendanceExplanation::ACCEPTED : HrAttendanceExplanation::REJECTED);
            $decider = $person['manager'] ?? $demo->personas['country'];
            $explanationRows[] = $demo->row(HrAttendanceExplanation::class, [
                'user_id' => $person['id'], 'work_date' => $day->toDateString(), 'original_status' => $status,
                'reason' => $demo->pick($reasons[$status]), 'corrected_in' => $correctedIn, 'corrected_out' => $correctedOut,
                'status' => $state, 'decided_by' => $state === HrAttendanceExplanation::PENDING ? null : $decider,
                'decided_at' => $state === HrAttendanceExplanation::PENDING ? null : $demo->at($day->addDays(2)->min($demo->today)),
                'decision_note' => $state === HrAttendanceExplanation::REJECTED ? 'Please apply for leave for this day instead.' : null,
            ], $demo->at($day->addDay()->min($demo->today)));
        }

        $demo->insert('hr_attendance_explanations', $explanationRows);
    }

    private function clock(int $minutes): string
    {
        return sprintf('%02d:%02d:%02d', intdiv($minutes, 60), $minutes % 60, $minutes * 7 % 60);
    }

    /**
     * About 150 movements over the year: most applied (and already on the file and in pay history), a few declined
     * or withdrawn, and six waiting for approval.
     */
    private function movements(): void
    {
        $demo = $this->demo;
        $grades = array_keys($demo->grades);
        $candidates = array_filter($demo->active(), fn (array $person): bool => $person['persona'] === null && ! in_array($person['level'], ['ceo', 'exec', 'country'], true) && $person['joined']->lessThan($demo->today->subMonths(14)));
        $count = $demo->scaled(150, 12);
        $rows = [];
        $payRows = [];

        foreach ($demo->sample($candidates, $count) as $person) {
            $kind = (string) $demo->weighted(['promotion' => 38, 'pay_change' => 24, 'transfer' => 18, 'role_change' => 12, 'manager_change' => 8]);
            $effective = $demo->today->subDays($demo->rand(10, 350))->startOfMonth();
            $status = (string) $demo->weighted([EmployeeMovement::APPLIED => 92, EmployeeMovement::DECLINED => 5, EmployeeMovement::CANCELLED => 3]);
            $grade = array_search($person['grade'], $grades, true);
            $changes = [];
            $pay = null;

            switch ($kind) {
                case 'promotion':
                    if ($grade === 0) {
                        $kind = 'pay_change';
                    } else {
                        $changes['grade_id'] = ['from' => $demo->grades[$grades[$grade - 1]], 'to' => $demo->grades[$person['grade']]];
                        $changes['designation'] = ['from' => preg_replace('/^Senior /', '', $person['designation']) === $person['designation'] ? 'Junior '.$person['designation'] : preg_replace('/^Senior /', '', $person['designation']), 'to' => $person['designation']];
                        $pay = OrgPart::payOf($demo, $person, 1.02);
                    }

                    break;
                case 'transfer':
                    $others = array_values(array_filter(array_keys($demo->companies), fn (int $id): bool => $id !== $person['unit'] && ($demo->companies[$id]['country'] === $person['country'] || $demo->chance(0.15))));

                    if ($others === []) {
                        $kind = 'role_change';

                        break;
                    }

                    $from = $demo->pick($others);
                    $changes['company_id'] = ['from' => $from, 'to' => $person['unit']];

                    if ($demo->companies[$from]['country'] !== $person['country']) {
                        $pay = OrgPart::payOf($demo, $person);
                    }

                    break;
                case 'role_change':
                    $changes['designation'] = ['from' => $demo->pick(['Coordinator', 'Officer', 'Executive', 'Assistant']), 'to' => $person['designation']];

                    break;
                case 'manager_change':
                    if ($person['manager'] === null) {
                        $kind = 'pay_change';

                        break;
                    }

                    $changes['reports_to_id'] = ['from' => $demo->people[$person['manager']]['manager'] ?? $person['manager'], 'to' => $person['manager']];

                    break;
            }

            if ($kind === 'pay_change') {
                $changes = [];
                $pay = OrgPart::payOf($demo, $person, 1.04);
            }

            $hr = $demo->hrFor[$person['unit']] ?? $demo->hrFor[$person['company']] ?? $demo->personas['chief'];
            $approver = $hr === $person['id'] ? $demo->personas['chief'] : ($kind === 'promotion' || $pay !== null ? $demo->personas['chief'] : $hr);
            $requested = $effective->subDays($demo->rand(5, 25));
            $decided = $requested->addDays($demo->rand(1, 6));
            $rows[] = $demo->row(EmployeeMovement::class, [
                'user_id' => $person['id'], 'kind' => $kind, 'effective_on' => $effective->toDateString(), 'changes' => $changes,
                'pay_change' => $pay === null ? null : json_encode($this->payParts($pay)), 'reason' => $this->reason($kind),
                'status' => $status, 'created_by' => $hr, 'decided_by' => $status === EmployeeMovement::CANCELLED ? null : $approver,
                'decided_at' => $status === EmployeeMovement::CANCELLED ? null : $demo->at($decided),
                'applied_at' => $status === EmployeeMovement::APPLIED ? $demo->at($effective, 6) : null,
                'decision_note' => $status === EmployeeMovement::DECLINED ? 'Not in this year\'s budget. Raise it again at the pay review.' : null,
            ], $demo->at($requested));

            if ($status === EmployeeMovement::APPLIED && $pay !== null) {
                $payRows[] = $demo->row(EmployeePay::class, [
                    'user_id' => $person['id'], 'effective_on' => $effective->toDateString(), ...$this->payParts($pay),
                    'reason' => mb_substr(EmployeeMovement::KINDS[$kind].': '.$this->reason($kind), 0, 200), 'created_by' => $approver,
                ], $demo->at($effective, 6));
            }
        }

        $pendingIn = ['MGT', 'MGT-AUH', 'MSA', 'MUK', 'MTI', 'MDE'];

        foreach ($pendingIn as $code) {
            $unit = $demo->codes[$code];
            $pool = array_filter($candidates, fn (array $person): bool => $person['unit'] === $unit && $person['grade'] !== 'K');

            if ($pool === []) {
                continue;
            }

            $person = $demo->pick(array_values($pool));
            $next = $grades[min(count($grades) - 1, array_search($person['grade'], $grades, true) + 1)];
            $hr = $demo->hrFor[$person['unit']] ?? $demo->hrFor[$person['company']] ?? $demo->personas['chief'];
            $rows[] = $demo->row(EmployeeMovement::class, [
                'user_id' => $person['id'], 'kind' => 'promotion', 'effective_on' => $demo->today->addMonthNoOverflow()->startOfMonth()->toDateString(),
                'changes' => ['grade_id' => ['from' => $demo->grades[$person['grade']], 'to' => $demo->grades[$next]], 'designation' => ['from' => $person['designation'], 'to' => 'Senior '.$person['designation']]],
                'pay_change' => json_encode($this->payParts(OrgPart::payOf($demo, [...$person, 'grade' => $next]))),
                'reason' => 'Promotion agreed at the mid-year review', 'status' => EmployeeMovement::PENDING, 'created_by' => $hr === $demo->personas['chief'] ? $demo->personas['country'] : $hr,
            ], $demo->at($demo->today->subDays($demo->rand(1, 6))));
        }

        $demo->insert('employee_movements', $rows);
        $demo->insert('employee_pay', $payRows);
    }

    /**
     * @param  array{currency: string, basic: float, housing: float|null, transport: float|null, other: float|null}  $pay
     * @return array{currency: string, basic: string, housing: string, transport: string, other: string}
     */
    private function payParts(array $pay): array
    {
        $money = fn (?float $amount): string => number_format((float) $amount, 2, '.', '');

        return ['currency' => $pay['currency'], 'basic' => $money($pay['basic']), 'housing' => $money($pay['housing']), 'transport' => $money($pay['transport']), 'other' => $money($pay['other'])];
    }

    private function reason(string $kind): string
    {
        return match ($kind) {
            'promotion' => $this->demo->pick(['Promotion after a strong appraisal', 'Took over the team lead role', 'Promotion into the open senior role']),
            'pay_change' => $this->demo->pick(['Market adjustment', 'Retention increase', 'Pay brought into the grade range', 'Additional responsibilities']),
            'transfer' => $this->demo->pick(['Moved to support the new contract', 'Transfer at own request', 'Team restructure']),
            'role_change' => $this->demo->pick(['New title to match the work', 'Role redesigned in the restructure']),
            default => $this->demo->pick(['Team restructure', 'Previous manager moved roles']),
        };
    }

    /** Ten requests to change personal or bank details waiting for HR, and some already decided. */
    private function changeRequests(): void
    {
        $demo = $this->demo;
        $people = array_filter($demo->active(), fn (array $person): bool => $person['role']->value !== 'human_resources' && $person['level'] !== 'ceo');
        $rows = [];
        $pending = $demo->scaled(10, 4);

        foreach ($demo->sample($people, $pending + $demo->scaled(30, 4)) as $index => $person) {
            $status = $index < $pending ? EmployeeChangeRequest::PENDING : (string) $demo->weighted([EmployeeChangeRequest::APPROVED => 85, EmployeeChangeRequest::DECLINED => 10, EmployeeChangeRequest::CANCELLED => 5]);
            [$kind, $proposal] = $this->proposal($person);
            $asked = $status === EmployeeChangeRequest::PENDING ? $demo->today->subDays($demo->rand(0, 9)) : $demo->today->subDays($demo->rand(15, 300));
            $rows[] = $demo->row(EmployeeChangeRequest::class, [
                'user_id' => $person['id'], 'kind' => $kind, 'proposal' => json_encode($proposal), 'status' => $status,
                'decided_by' => in_array($status, [EmployeeChangeRequest::PENDING, EmployeeChangeRequest::CANCELLED], true) ? null : ($demo->hrFor[$person['company']] ?? $demo->personas['chief']),
                'decided_at' => in_array($status, [EmployeeChangeRequest::PENDING, EmployeeChangeRequest::CANCELLED], true) ? null : $demo->at($asked->addDays(2)),
                'decision_note' => $status === EmployeeChangeRequest::DECLINED ? 'Please attach the marriage certificate and send it again.' : null,
            ], $demo->at($asked));
        }

        $employee = $demo->people[$demo->personas['employee']];
        $rows[] = $demo->row(EmployeeChangeRequest::class, [
            'user_id' => $employee['id'], 'kind' => 'bank', 'proposal' => json_encode(['bank_name' => 'Emirates Gulf Bank', 'bank_account' => 'AE07 0331 2345 6789 0123 456']),
            'status' => EmployeeChangeRequest::PENDING,
        ], $demo->at($demo->today->subDays(2)));

        $demo->insert('employee_change_requests', $rows);
    }

    /**
     * @param  array<string, mixed>  $person
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function proposal(array $person): array
    {
        $demo = $this->demo;

        return match ($demo->rand(1, 4)) {
            1 => ['personal', ['marital_status' => 'married']],
            2 => ['bank', ['bank_name' => $demo->pick(['Emirates Gulf Bank', 'Thames Bank', 'Deccan National Bank', 'Riyadh Capital Bank']), 'bank_account' => strtoupper($person['country']).$demo->rand(10, 99).' '.$demo->rand(1000, 9999).' '.$demo->rand(1000, 9999).' '.$demo->rand(1000, 9999)]],
            3 => ['dependant', ['action' => 'add', 'name' => Names::draw($demo, $person['nationality'], $demo->chance(0.5) ? 'female' : 'male')['first'].' '.$person['last'], 'relation' => 'child', 'date_of_birth' => $demo->today->subDays($demo->rand(10, 60))->toDateString(), 'is_nominee' => false]],
            default => ['personal', ['nationality' => $person['nationality'], 'date_of_birth' => $person['dob']->toDateString()]],
        };
    }

    /** The year's leavers: an accepted resignation or other exit for each, with the exit interview for most. */
    private function leavers(): void
    {
        $demo = $this->demo;
        $rows = [];

        foreach ($demo->people as $person) {
            if ($person['left'] === null || $person['active']) {
                continue;
            }

            $kind = (string) $demo->weighted([HrSeparation::RESIGNATION => 80, 'termination' => 6, 'end_of_contract' => 8, 'probation_failure' => 3, 'redundancy' => 3]);
            $notice = in_array($person['grade'], ['H', 'I', 'J', 'K'], true) ? 3 : (in_array($person['grade'], ['F', 'G'], true) ? 2 : 1);
            $left = $person['left'];
            $submitted = $left->subMonthsNoOverflow($notice)->subDays($demo->rand(0, 5));
            $reason = $kind === HrSeparation::RESIGNATION ? (string) $demo->weighted(['better_offer' => 30, 'career_growth' => 18, 'pay' => 12, 'manager' => 7, 'workload' => 6, 'relocation' => 10, 'family' => 9, 'health' => 2, 'study' => 3, 'other' => 3]) : null;
            $hr = $demo->hrFor[$person['unit']] ?? $demo->hrFor[$person['company']] ?? $demo->personas['chief'];
            $interviewed = $demo->chance(0.7);
            $rehire = $kind === HrSeparation::RESIGNATION ? $demo->chance(0.85) : false;
            $rows[] = $demo->row(HrSeparation::class, [
                'user_id' => $person['id'], 'kind' => $kind, 'status' => HrSeparation::ACCEPTED, 'reason_category' => $reason,
                'reason' => $kind === HrSeparation::RESIGNATION ? 'I have decided to move on and thank the team for the support.' : 'Recorded by HR.',
                'evidence_note' => $kind === HrSeparation::RESIGNATION ? null : 'Letter on the employee file.',
                'submitted_on' => $submitted->toDateString(), 'requested_last_day' => $left->toDateString(), 'notice_months' => $notice,
                'earliest_last_day' => $submitted->addMonthsNoOverflow($notice)->toDateString(), 'last_working_day' => $left->toDateString(),
                'notice_change' => $left->lessThan($submitted->addMonthsNoOverflow($notice)) ? 'shortened' : null,
                'notice_change_reason' => $left->lessThan($submitted->addMonthsNoOverflow($notice)) ? 'Hand-over finished early.' : null,
                'notice_pay_days' => 0, 'acknowledged_by' => $person['manager'], 'acknowledged_at' => $person['manager'] === null ? null : $demo->at($submitted->addDay()),
                'created_by' => $kind === HrSeparation::RESIGNATION ? $person['id'] : $hr, 'decided_by' => $hr, 'decided_at' => $demo->at($submitted->addDays(3)),
                'interview_on' => $interviewed ? $left->subDays($demo->rand(1, 5))->toDateString() : null,
                'interviewer_id' => $interviewed ? $hr : null,
                'interview_summary' => $interviewed ? $demo->pick(['Enjoyed the team; leaving for a larger role elsewhere.', 'Wanted clearer progression. Would consider coming back.', 'Family is moving abroad. Positive about the company.', 'Felt the workload was too high in the last quarter.']) : null,
                'rehire_eligible' => $rehire,
            ], $demo->at($submitted));

            DB::table('employee_profiles')->where('user_id', $person['id'])->update([
                'exit_type' => HrSeparation::EXIT_TYPES[$kind],
                'exit_reason' => $reason === null ? HrSeparation::KINDS[$kind] : HrSeparation::REASONS[$reason],
                'resigned_on' => $kind === HrSeparation::RESIGNATION ? $submitted->format('Y-m-d H:i:s') : null,
                'rehire_eligible' => $rehire,
            ]);
        }

        $demo->insert('hr_separations', $rows);
    }

    /** Eight resignations in progress: two waiting for the manager, two for HR, four accepted and working notice. */
    private function notice(): void
    {
        $demo = $this->demo;
        $managers = array_flip(array_filter(array_column($demo->people, 'manager')));
        $pool = array_filter($demo->active(), fn (array $person): bool => $person['persona'] === null && ! isset($managers[$person['id']]) && $person['joined']->lessThan($demo->today->subYear()) && $person['manager'] !== null);
        $count = $demo->scaled(8, 4);
        $preferred = array_filter($pool, fn (array $person): bool => in_array($person['country'], ['AE', 'SA'], true));
        $chosen = $demo->sample($preferred, $count);
        $accepted = [];

        foreach ($chosen as $index => $person) {
            $status = match (true) {
                $index < 2 => HrSeparation::SUBMITTED,
                $index < 4 => HrSeparation::ACKNOWLEDGED,
                default => HrSeparation::ACCEPTED,
            };
            $notice = in_array($person['grade'], ['F', 'G'], true) ? 2 : 1;
            $submitted = $status === HrSeparation::ACCEPTED ? $demo->today->subDays($demo->rand(8, 25)) : $demo->today->subDays($demo->rand(0, 4));
            $lastDay = $submitted->addMonthsNoOverflow($notice);
            $hr = $demo->hrFor[$person['unit']] ?? $demo->hrFor[$person['company']] ?? $demo->personas['chief'];
            $reason = (string) $demo->weighted(['better_offer' => 40, 'career_growth' => 25, 'relocation' => 15, 'family' => 10, 'study' => 10]);
            $id = $demo->insertGetId('hr_separations', $demo->row(HrSeparation::class, [
                'user_id' => $person['id'], 'kind' => HrSeparation::RESIGNATION, 'status' => $status, 'reason_category' => $reason,
                'reason' => 'I would like to thank you for the opportunity. I have accepted a role elsewhere.',
                'submitted_on' => $submitted->toDateString(), 'requested_last_day' => $lastDay->toDateString(), 'notice_months' => $notice,
                'earliest_last_day' => $lastDay->toDateString(), 'last_working_day' => $status === HrSeparation::ACCEPTED ? $lastDay->toDateString() : null,
                'notice_pay_days' => 0, 'created_by' => $person['id'],
                'acknowledged_by' => $status === HrSeparation::SUBMITTED ? null : $person['manager'],
                'acknowledged_at' => $status === HrSeparation::SUBMITTED ? null : $demo->at($submitted->addDay()->min($demo->today)),
                'manager_comment' => $status === HrSeparation::SUBMITTED ? null : 'Discussed with them; we could not match the offer.',
                'decided_by' => $status === HrSeparation::ACCEPTED ? $hr : null,
                'decided_at' => $status === HrSeparation::ACCEPTED ? $demo->at($submitted->addDays(3)) : null,
            ], $demo->at($submitted)));

            if ($status === HrSeparation::ACCEPTED) {
                DB::table('employee_profiles')->where('user_id', $person['id'])->update([
                    'left_on' => $lastDay->format('Y-m-d H:i:s'), 'exit_type' => 'resignation', 'exit_reason' => HrSeparation::REASONS[$reason],
                    'resigned_on' => $submitted->format('Y-m-d H:i:s'),
                ]);
                $accepted[$id] = $person;
            }
        }

        foreach ($accepted as $person) {
            $this->checklist($person['id'], ChecklistKind::Offboarding, $demo->hrFor[$person['company']] ?? $demo->personas['chief']);
        }
    }

    /** Onboarding checklists for people who joined in the last two months, partly done. */
    private function onboarding(): void
    {
        $demo = $this->demo;

        foreach ($demo->active() as $person) {
            if ($person['joined']->greaterThan($demo->today->subDays(60)) && $person['persona'] === null) {
                $this->checklist($person['id'], ChecklistKind::Onboarding, $demo->hrFor[$person['company']] ?? $demo->personas['chief']);
            }
        }
    }

    private function checklist(int $userId, ChecklistKind $kind, int $actorId): void
    {
        $demo = $this->demo;
        $person = User::query()->with(['employeeProfile', 'reportsTo'])->findOrFail($userId);
        app(Checklists::class)->start($person, $kind, User::query()->findOrFail($actorId));
        $tasks = EmployeeTask::query()->where('user_id', $userId)->where('kind', $kind->value)->orderBy('sort_order')->pluck('id')->all();
        $done = (int) floor(count($tasks) * $demo->rand(20, 80) / 100);

        if ($done > 0) {
            EmployeeTask::query()->whereIn('id', array_slice($tasks, 0, $done))->update(['done_at' => $demo->at($demo->today->subDays($demo->rand(0, 10))), 'done_by' => $actorId]);
        }
    }

    /** Final settlements for two recent leavers in the UAE and Saudi Arabia: one finalised, one still a draft. */
    private function settlements(): void
    {
        $demo = $this->demo;
        $recent = DB::table('hr_separations')->join('hr_companies', 'hr_companies.id', '=', DB::raw('(select company_id from employee_profiles where employee_profiles.user_id = hr_separations.user_id)'))
            ->whereIn('hr_companies.country', ['AE', 'SA'])->where('hr_separations.status', HrSeparation::ACCEPTED)
            ->where('hr_separations.last_working_day', '<', $demo->today->toDateString())
            ->orderByDesc('hr_separations.last_working_day')->limit(2)->pluck('hr_separations.id')->all();
        $chief = $demo->persona('chief');
        $admin = $demo->persona('admin');
        $service = app(Settlements::class);

        foreach ($recent as $index => $id) {
            try {
                $separation = HrSeparation::query()->with(['user.employeeProfile', 'settlement'])->findOrFail($id);
                $settlement = $service->calculate($separation, $chief);

                if ($index === 0) {
                    $service->finalise($settlement, $admin);
                }
            } catch (Throwable $failure) {
                $this->skipped[] = 'Settlement for separation '.$id.': '.$failure::class.': '.$failure->getMessage();
            }
        }
    }
}
