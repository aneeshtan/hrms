<?php

namespace App\Hr\Payroll;

use App\Audit\AuditLogger;
use App\Auth\Role;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\LeaveRules\LeaveTypes;
use App\Hr\LeaveStatus;
use App\Hr\Org\Pay;
use App\Hr\Reports\EmployeeMaster;
use App\Hr\Rewards\CsvSheet;
use App\Hr\Rewards\SecondPerson;
use App\Models\EmployeeMovement;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrAttendanceDay;
use App\Models\HrBonusLine;
use App\Models\HrBonusRun;
use App\Models\HrCompany;
use App\Models\HrExpenseClaim;
use App\Models\HrLeaveEncashment;
use App\Models\HrPayComponent;
use App\Models\HrPayrollRun;
use App\Models\HrPayrollRunLine;
use App\Models\HrSettlement;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The monthly payroll inputs of a company, gathered for its external payroll provider. HRMS does not work out
 * tax, social security or net pay: it puts together, per person, the pay in force at month end, the calendar days to
 * pay for joiners and leavers, unpaid leave, approved overtime and expenses, a bonus approved for payout that month,
 * a finalised final settlement and one-off lines HR adds, each with its working. One person in HR prepares the run;
 * someone else, who has no line in it, checks it; HR then marks it sent to the provider and locks it. A change after
 * the check puts the run back to draft, and whoever changed it becomes its preparer. Amounts never go into the audit log.
 *
 * For a company whose payroll is worked out here (HrCompany::payroll_engine), PayrollEngine also takes each line from
 * gross to net whenever it is gathered or changed, releases payslips once the run is marked paid, and HR can open
 * off-cycle runs beside the month's run for chosen people (a bonus, arrears, a correction) paid by one-off lines only.
 */
final class PayrollRuns
{
    /** The provider file, one row per person, in this order and with these names. */
    public const COLUMNS = [
        'employee_no', 'name', 'company', 'currency', 'basic', 'housing', 'transport', 'other', 'gross', 'days_paid',
        'unpaid_days', 'overtime_hours', 'expenses', 'bonus', 'settlement', 'one_offs', 'net_change_note',
    ];

    /** Provided by the Attendance module when it is installed. */
    public const ATTENDANCE = 'App\\Hr\\Attendance\\AttendanceSummary';

    /** Provided by the Travel module when it is installed. */
    public const EXPENSES = 'App\\Hr\\Travel\\ExpenseClaims';

    /** Provided by the Attendance module when it is installed: who is paid overtime. */
    public const ATTENDANCE_SETTINGS = 'App\\Hr\\Attendance\\AttendanceSettings';

    /** Provided by the Attendance module when it is installed: overtime rates by working day, rest day and holiday. */
    public const OVERTIME_RATES = 'App\\Hr\\Attendance\\OvertimeRates';

    public const MAX_ONE_OFFS = 12;

    /** What each run took in, so nothing is paid twice or lost. */
    public const ITEMS = 'hr_payroll_run_items';

    public const ITEM_BONUS = 'bonus';

    public const ITEM_SETTLEMENT = 'settlement';

    public const ITEM_EXPENSE = 'expense_claim';

    public const ITEM_OVERTIME = 'overtime_day';

    public const ITEM_ENCASHMENT = 'leave_encashment';

    /** The note on a line whose bonus is in another currency and is left out of its totals. */
    public const OTHER_CURRENCY_NOTE = 'bonus in another currency not included';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly HrAccess $access,
        private readonly Pay $pay,
        private readonly LeaveDesk $leave,
        private readonly LeaveTypes $leaveTypes,
        private readonly SecondPerson $second,
        private readonly PayAccess $payAccess,
        private readonly PayrollEngine $engine,
    ) {}

    /** Whether the Attendance module is there to give overtime and absences. */
    public static function hasAttendance(): bool
    {
        return class_exists(self::ATTENDANCE);
    }

    /** Whether the Travel module is there to give approved expense claims. */
    public static function hasExpenses(): bool
    {
        return class_exists(self::EXPENSES);
    }

    /**
     * The runs of the companies whose pay the person works with, newest month first.
     *
     * @return Collection<int, HrPayrollRun>
     */
    public function recent(User $actor, int $limit = 36): Collection
    {
        return $this->payAccess->scope($actor)->constrainByCompany(HrPayrollRun::query())
            ->with(['company:id,name', 'preparer:id,name', 'checker:id,name'])
            ->withCount('lines')
            ->orderByDesc('year')
            ->orderByDesc('month')
            ->orderBy('company_id')
            ->limit($limit)
            ->get();
    }

    /**
     * Opens a month for a company and gathers its lines. A company has one run a month. With $includeBranches the run
     * also takes in the people of every branch under the company who are not in another run of the month.
     */
    public function open(HrCompany $company, int $year, int $month, User $actor, bool $includeBranches = false): HrPayrollRun
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->payAccess->authorizeCompanies($actor, $includeBranches ? PayAccess::withBranches($company->id) : [$company->id]);

        if (HrPayrollRun::query()->where('company_id', $company->id)->where('year', $year)->where('month', $month)->where('off_cycle_no', 0)->exists()) {
            throw new LeaveDenied('The payroll of '.$company->name.' for '.CarbonImmutable::create($year, $month, 1)->format('F Y').' is already open.');
        }

        $run = DB::transaction(function () use ($company, $year, $month, $actor, $includeBranches): HrPayrollRun {
            $run = HrPayrollRun::query()->create([
                'company_id' => $company->id,
                'year' => $year,
                'month' => $month,
                'include_branches' => $includeBranches,
                'status' => HrPayrollRun::DRAFT,
                'prepared_by' => $actor->id,
            ]);
            $this->gather($run, []);

            return $run;
        });

        $this->audit->record('hr_payroll_run_opened', $actor, 'hr_payroll_run', $run->id, null, [
            'company_id' => $company->id, 'year' => $year, 'month' => $month, 'include_branches' => $includeBranches, 'lines' => $run->lines()->count(),
        ]);
        $this->askToCheck($run, $actor);

        return $run;
    }

    /** Gathers the lines again from what is on file now. One-off lines are kept. */
    public function assemble(HrPayrollRun $run, User $actor): HrPayrollRun
    {
        $this->assertOpen($run, $actor);

        DB::transaction(function () use ($run, $actor): void {
            if ($run->isOffCycle()) {
                $this->engine->calculateRun($run);
            } else {
                $kept = $run->lines()->get()->mapWithKeys(fn (HrPayrollRunLine $line): array => [$line->user_id => $line->oneOffItems()])->all();
                $this->gather($run, $kept);
            }

            $this->changedBy($run, $actor);
        });

        $this->audit->record('hr_payroll_run_assembled', $actor, 'hr_payroll_run', $run->id, null, ['lines' => $run->lines()->count()]);

        return $run;
    }

    /**
     * Opens an off-cycle run of a company's month for chosen people: a bonus, arrears or a correction paid beside the
     * month's own run. Only for a company whose payroll is worked out here. Its lines hold one-off lines only; with a
     * component and amount, each person starts with that one-off line. The preparer never lists themselves.
     *
     * @param  list<int>  $userIds
     * @param  array{label: string, amount: float, component: string}|null  $first
     */
    public function openOffCycle(HrCompany $company, int $year, int $month, string $title, array $userIds, User $actor, ?array $first = null, bool $includeBranches = false): HrPayrollRun
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $companyIds = $includeBranches ? PayAccess::withBranches($company->id) : [$company->id];
        $this->payAccess->authorizeCompanies($actor, $companyIds);

        if (! $company->payroll_engine) {
            throw new LeaveDenied('Off-cycle runs are for a company whose payroll is worked out here. Turn that on under Pay components first.');
        }

        if (in_array($actor->id, $userIds, true)) {
            throw new LeaveDenied('Someone else in HR, or an administrator, changes your own payroll line.');
        }

        $people = User::query()->whereIn('id', $userIds)->whereHas('employeeProfile', fn ($profile) => $profile->whereIn('company_id', $companyIds))->with('employeeProfile')->orderBy('name')->get();

        if ($people->isEmpty() || $people->count() !== count(array_unique($userIds))) {
            throw new LeaveDenied('Choose people of '.$company->name.' for the off-cycle run.');
        }

        $start = CarbonImmutable::create($year, $month, 1);
        $end = $start->endOfMonth()->startOfDay();

        $run = DB::transaction(function () use ($company, $year, $month, $title, $people, $actor, $first, $includeBranches, $start, $end): HrPayrollRun {
            $number = (int) HrPayrollRun::query()->where('company_id', $company->id)->where('year', $year)->where('month', $month)->lockForUpdate()->max('off_cycle_no') + 1;

            if ($number > 250) {
                throw new LeaveDenied('This month has too many off-cycle runs.');
            }

            $run = HrPayrollRun::query()->create([
                'company_id' => $company->id,
                'year' => $year,
                'month' => $month,
                'off_cycle_no' => $number,
                'title' => mb_substr(trim($title), 0, 120),
                'include_branches' => $includeBranches,
                'status' => HrPayrollRun::DRAFT,
                'prepared_by' => $actor->id,
            ]);

            foreach ($people as $person) {
                $profile = $person->employeeProfile;
                $items = $first === null ? [] : [['label' => mb_substr(trim($first['label']), 0, 120), 'amount' => round(abs($first['amount']), 2), 'component' => $first['component']]];
                $line = HrPayrollRunLine::query()->create([
                    'run_id' => $run->id,
                    'user_id' => $person->id,
                    'cost_centre_id' => $profile?->cost_centre_id,
                    'employee_no' => $profile?->employee_no,
                    'currency' => strtoupper((string) ($this->pay->current($person, $end)?->currency ?: ($company->currency ?: 'USD'))),
                    'gross' => '0.00',
                    'days_in_month' => $start->daysInMonth,
                    'days_paid' => '0.00',
                    'unpaid_days' => '0.00',
                    'bonus' => '0.00',
                    'settlement' => '0.00',
                    'one_offs' => json_encode($items, JSON_THROW_ON_ERROR),
                    'working' => json_encode(['Off-cycle run ('.$run->title.'): only its one-off lines are paid. Monthly pay, leave, overtime and loans are in the month\'s own run.'], JSON_THROW_ON_ERROR),
                    'note' => $this->noteFor([], $items),
                ]);
                $line->setRelation('user', $person);
                $this->engine->calculateLine($run, $line);
            }

            return $run;
        });

        $this->audit->record('hr_payroll_run_opened', $actor, 'hr_payroll_run', $run->id, null, [
            'company_id' => $company->id, 'year' => $year, 'month' => $month, 'off_cycle_no' => $run->off_cycle_no, 'title' => $run->title, 'lines' => $people->count(),
        ]);
        $this->askToCheck($run, $actor);

        return $run;
    }

    /**
     * Adds a one-off allowance or deduction to a person's line, optionally as one of the company's one-off components.
     *
     * @param  array{label?: string|null, amount: int|float|string, direction: string, component?: string|null}  $input
     */
    public function addOneOff(HrPayrollRun $run, HrPayrollRunLine $line, array $input, User $actor): HrPayrollRunLine
    {
        $this->assertLineOf($run, $line);
        $this->assertOpen($run, $actor);
        $this->assertNotOwn($line, $actor);

        $items = $line->oneOffItems();

        if (count($items) >= self::MAX_ONE_OFFS) {
            throw new LeaveDenied('A line holds up to '.self::MAX_ONE_OFFS.' one-off lines. Remove one first.');
        }

        $amount = round(abs((float) $input['amount']), 2);

        if ($amount === 0.0) {
            throw new LeaveDenied('Enter an amount above zero.');
        }

        $component = trim((string) ($input['component'] ?? ''));
        $item = ['label' => mb_substr(trim((string) ($input['label'] ?? '')), 0, 120), 'amount' => $input['direction'] === 'deduction' ? -$amount : $amount];

        if ($component !== '') {
            $chosen = HrPayComponent::query()->where('company_id', $run->company_id)->where('code', $component)->where('recurrence', HrPayComponent::ONE_OFF)->where('is_active', true)->first();

            if ($chosen === null) {
                throw new LeaveDenied('Choose one of the company\'s one-off components.');
            }

            $item['component'] = $chosen->code;
            $item['label'] = $item['label'] === '' ? $chosen->name : $item['label'];
        }

        if ($item['label'] === '') {
            throw new LeaveDenied('Say what the one-off line is for.');
        }

        $items[] = $item;

        DB::transaction(function () use ($line, $items, $run, $actor): void {
            $this->storeOneOffs($line, $items);
            $this->engine->calculateLine($run, $line);
            $this->changedBy($run, $actor);
        });

        $this->audit->record('hr_payroll_one_off_added', $actor, 'hr_payroll_run', $run->id, null, ['user_id' => $line->user_id, 'direction' => $input['direction']]);

        return $line;
    }

    public function removeOneOff(HrPayrollRun $run, HrPayrollRunLine $line, int $index, User $actor): HrPayrollRunLine
    {
        $this->assertLineOf($run, $line);
        $this->assertOpen($run, $actor);
        $this->assertNotOwn($line, $actor);

        $items = $line->oneOffItems();

        if (! array_key_exists($index, $items)) {
            throw new LeaveDenied('That one-off line is no longer there.');
        }

        if (isset($items[$index]['encashment_id'])) {
            throw new LeaveDenied('This line is leave paid out, approved on Leave rules. It is paid with this run.');
        }

        unset($items[$index]);

        DB::transaction(function () use ($line, $items, $run, $actor): void {
            $this->storeOneOffs($line, array_values($items));
            $this->engine->calculateLine($run, $line);
            $this->changedBy($run, $actor);
        });

        $this->audit->record('hr_payroll_one_off_removed', $actor, 'hr_payroll_run', $run->id, null, ['user_id' => $line->user_id]);

        return $line;
    }

    /** Why this person may not check the run, or null when they may. */
    public function checkRefusal(User $actor, HrPayrollRun $run): ?string
    {
        if (! $this->access->manages($actor)) {
            return 'Only HR or an administrator checks payroll.';
        }

        if (! $this->coversRun($actor, $run)) {
            return 'HR who looks after '.($run->company?->name ?? 'this company').' and sees its pay checks this run.';
        }

        if ($run->status !== HrPayrollRun::DRAFT) {
            return 'This run is '.lcfirst(HrPayrollRun::STATUSES[$run->status] ?? $run->status).', so there is nothing to check.';
        }

        if ($run->prepared_by === $actor->id) {
            return 'You prepared or last changed this run. A second person in HR, or an administrator, checks it.';
        }

        if ($run->lines()->where('user_id', $actor->id)->exists()) {
            return 'Your own pay is in this run, so another person in HR, or an administrator, checks it.';
        }

        return null;
    }

    public function check(HrPayrollRun $run, User $actor): HrPayrollRun
    {
        $this->authorizeRun($run, $actor);

        $refusal = $this->checkRefusal($actor, $run);

        if ($refusal !== null) {
            throw new LeaveDenied($refusal);
        }

        $run->update(['status' => HrPayrollRun::CHECKED, 'checked_by' => $actor->id, 'checked_at' => now()]);
        $this->audit->record('hr_payroll_run_checked', $actor, 'hr_payroll_run', $run->id, null, ['prepared_by' => $run->prepared_by]);

        return $run;
    }

    /** HR notes that the checked run went to the provider, and how. */
    public function markSent(HrPayrollRun $run, string $note, User $actor): HrPayrollRun
    {
        $this->authorizeRun($run, $actor);

        if ($run->status !== HrPayrollRun::CHECKED) {
            throw new LeaveDenied('A run goes to the provider once someone other than its preparer has checked it.');
        }

        $run->update(['status' => HrPayrollRun::SENT, 'sent_by' => $actor->id, 'sent_at' => now(), 'sent_note' => mb_substr(trim($note), 0, 300)]);
        $this->audit->record('hr_payroll_run_sent', $actor, 'hr_payroll_run', $run->id, null, ['note' => $run->sent_note]);
        $this->engine->release($run);

        return $run;
    }

    public function lock(HrPayrollRun $run, User $actor): HrPayrollRun
    {
        $this->authorizeRun($run, $actor);

        if ($run->status !== HrPayrollRun::SENT) {
            throw new LeaveDenied('A run is locked once it has been sent to the provider.');
        }

        $run->update(['status' => HrPayrollRun::LOCKED, 'locked_by' => $actor->id, 'locked_at' => now()]);
        $this->audit->record('hr_payroll_run_locked', $actor, 'hr_payroll_run', $run->id);

        return $run;
    }

    /**
     * The lines of a run with their people, in name order. Opening them is noted in the audit log.
     *
     * @return Collection<int, HrPayrollRunLine>
     */
    public function lines(HrPayrollRun $run, User $actor): Collection
    {
        $this->authorizeRun($run, $actor);

        $lines = $run->lines()->with(['user:id,name,email', 'costCentre:id,code,name'])->get()
            ->sortBy(fn (HrPayrollRunLine $line): string => mb_strtolower((string) $line->user?->name))->values();
        $this->audit->record(Pay::VIEWED, $actor, 'hr_payroll_run', $run->id, null, null, ['shown' => ['pay'], 'count' => $lines->count()]);

        return $lines;
    }

    /**
     * The file for the payroll provider. Every download is recorded in the audit log.
     */
    public function csv(HrPayrollRun $run, User $actor): string
    {
        $this->authorizeRun($run, $actor);

        $run->loadMissing('company');
        $lines = $run->lines()->with('user:id,name')->get()->sortBy(fn (HrPayrollRunLine $line): string => mb_strtolower((string) $line->user?->name));

        $this->audit->record(EmployeeMaster::EXPORTED, $actor, 'hr_payroll_run', $run->id, null, null, [
            'scope' => 'payroll provider file',
            'company_id' => $run->company_id,
            'period' => $run->monthStart()->format('Y-m'),
            'status' => $run->status,
            'rows' => $lines->count(),
            'format' => 'csv',
            'shown' => ['pay'],
        ]);

        $money = fn (?string $value): string => $value === null ? '' : number_format((float) $value, 2, '.', '');

        return CsvSheet::write(self::COLUMNS, $lines->map(fn (HrPayrollRunLine $line): array => [
            $line->employee_no,
            $line->user?->name,
            $run->company?->name,
            $line->currency,
            $money($line->basic),
            $money($line->housing),
            $money($line->transport),
            $money($line->other),
            $money($line->gross),
            $line->days_paid,
            $line->unpaid_days,
            $line->overtime_hours ?? '',
            $money($line->expenses),
            $money($line->bonus),
            $money($line->settlement),
            number_format($line->oneOffTotal(), 2, '.', ''),
            $line->note ?? '',
        ]));
    }

    /**
     * The companies whose people a run pays: its company, and every branch under it when the run takes them in.
     *
     * @return list<int>
     */
    public function companyIdsOf(HrPayrollRun $run): array
    {
        return (bool) $run->include_branches ? PayAccess::withBranches($run->company_id) : [$run->company_id];
    }

    /** Whether the person does HR for, and sees the pay of, every company the run pays. */
    public function coversRun(User $actor, HrPayrollRun $run): bool
    {
        foreach ($this->companyIdsOf($run) as $companyId) {
            if (! $this->payAccess->coversCompany($actor, $companyId)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Refuses unless the person holds Manage HR, does HR for every company the run pays and sees their pay.
     *
     * @throws AuthorizationException
     */
    public function authorizeRun(HrPayrollRun $run, User $actor): void
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->payAccess->authorizeCompanies($actor, $this->companyIdsOf($run));
    }

    /**
     * The people on a company's payroll in a month: employed on at least one of its days, consultants aside. People
     * who left are included in the month they left, even when their account is already disabled. Given several
     * companies (a run that takes in its branches), the people of all of them.
     *
     * @param  list<int>|null  $companyIds  The companies to take people from; the company alone when null.
     * @return Collection<int, User>
     */
    public function people(HrCompany $company, CarbonImmutable $start, CarbonImmutable $end, ?array $companyIds = null): Collection
    {
        return User::query()
            ->where(fn ($query) => $query->whereNull('role')->orWhere('role', '!=', Role::MachineService->value))
            ->whereHas('employeeProfile', fn ($profile) => $profile
                ->whereIn('company_id', $companyIds ?? [$company->id])
                ->where(fn ($type) => $type->whereNull('employment_type')->orWhere('employment_type', '!=', 'consultant'))
                ->where(fn ($joined) => $joined->whereNull('joined_on')->orWhereDate('joined_on', '<=', $end->toDateString()))
                ->where(fn ($left) => $left->whereNull('left_on')->orWhereDate('left_on', '>=', $start->toDateString())))
            ->where(fn ($query) => $query->where('is_active', true)->orWhereHas('employeeProfile', fn ($profile) => $profile->whereNotNull('left_on')))
            ->with(['employeeProfile'])
            ->orderBy('name')
            ->get();
    }

    /**
     * Works out every line of the run afresh. The run first releases the bonuses, settlements, expense claims and
     * overtime it took in before, then takes every one dated up to its month end that no other run has taken, back to
     * the company's first run. One approved after its own month's run was sent is so brought forward, never lost.
     *
     * @param  array<int, list<array{label: string, amount: float}>>  $oneOffs  One-off lines to keep, by person.
     */
    private function gather(HrPayrollRun $run, array $oneOffs): void
    {
        $run->loadMissing('company');
        $start = $run->monthStart();
        $end = $run->monthEnd();
        $since = $this->firstMonth($run);

        DB::table(self::ITEMS)->where('run_id', $run->id)->delete();

        $companyIds = $this->companyIdsOf($run);
        $companyStaff = EmployeeProfile::query()->select('user_id')->whereIn('company_id', $companyIds);
        $taken = fn (string $type): Collection => DB::table(self::ITEMS)->where('source_type', $type)->pluck('source_id');

        $bonuses = HrBonusLine::query()
            ->whereIn('user_id', $companyStaff)
            ->where('eligible', true)
            ->whereNotIn('id', $taken(self::ITEM_BONUS))
            ->whereHas('run', fn ($bonusRun) => $bonusRun->where('status', HrBonusRun::APPROVED)
                ->whereDate('pay_on', '>=', $since->toDateString())
                ->whereDate('pay_on', '<=', $end->toDateString()))
            ->with('run')
            ->get()
            ->groupBy('user_id');

        $settlements = HrSettlement::query()
            ->whereIn('user_id', $companyStaff)
            ->where('status', HrSettlement::FINALISED)
            ->whereNotIn('id', $taken(self::ITEM_SETTLEMENT))
            ->whereDate('left_on', '>=', $since->toDateString())
            ->whereDate('left_on', '<=', $end->toDateString())
            ->get()
            ->groupBy('user_id');

        $claims = ! self::hasExpenses() ? collect() : HrExpenseClaim::query()
            ->whereIn('user_id', $companyStaff)
            ->where('status', HrExpenseClaim::APPROVED)
            ->where('payment_method', HrExpenseClaim::PAID_WITH_SALARY)
            ->whereNotIn('id', $taken(self::ITEM_EXPENSE))
            ->whereDate('payment_month', '>=', $since->toDateString())
            ->whereDate('payment_month', '<=', $start->toDateString())
            ->get()
            ->groupBy('user_id');

        $overtimeTaken = $taken(self::ITEM_OVERTIME);
        $overtimeDays = ! self::hasAttendance() ? collect() : HrAttendanceDay::query()
            ->whereIn('user_id', $companyStaff)
            ->where('overtime_approved_minutes', '>', 0)
            ->whereNotNull('overtime_decided_at')
            ->whereDate('work_date', '>=', $since->toDateString())
            ->whereDate('work_date', '<=', $end->toDateString())
            ->orderBy('work_date')
            ->get(['id', 'user_id', 'work_date', 'overtime_approved_minutes'])
            ->each(fn (HrAttendanceDay $day) => $day->setAttribute('taken_elsewhere', $overtimeTaken->contains($day->id)))
            ->groupBy('user_id');

        $encashments = HrLeaveEncashment::query()
            ->whereIn('user_id', $companyStaff)
            ->where('status', HrLeaveEncashment::APPROVED)
            ->whereNotIn('id', $taken(self::ITEM_ENCASHMENT))
            ->where('decided_at', '<=', $end->endOfDay())
            ->orderBy('id')
            ->get()
            ->groupBy('user_id');

        $people = $this->people($run->company, $start, $end, $companyIds);
        $broughtForward = collect([
            ...$bonuses->keys(), ...$settlements->keys(), ...$claims->keys(),
            ...$overtimeDays->filter(fn (Collection $days): bool => $days->contains(fn (HrAttendanceDay $day): bool => ! $day->taken_elsewhere && $day->work_date->lt($start)))->keys(),
        ])->unique()->diff($people->pluck('id'));

        if ($broughtForward->isNotEmpty()) {
            $people = $people->concat(User::query()->whereIn('id', $broughtForward)->with('employeeProfile')->get())->values();
        }

        $people = $this->withoutPeopleInOtherRuns($run, $people);

        $ids = $people->pluck('id');

        $movements = EmployeeMovement::query()
            ->whereIn('user_id', $ids)
            ->whereNotNull('pay_change')
            ->whereIn('status', [EmployeeMovement::APPROVED, EmployeeMovement::APPLIED])
            ->whereDate('effective_on', '<=', $end->toDateString())
            ->orderBy('effective_on')
            ->get()
            ->groupBy('user_id');

        $run->lines()->whereNotIn('user_id', $ids)->delete();

        foreach ($people as $person) {
            $attributes = $this->lineFor(
                $run,
                $person,
                $bonuses->get($person->id, collect()),
                $settlements->get($person->id, collect()),
                $movements->get($person->id, collect()),
                $claims->get($person->id, collect()),
                $overtimeDays->get($person->id, collect()),
            );

            $noteParts = $attributes['note_parts'];
            $items = $attributes['items'];
            unset($attributes['note_parts'], $attributes['items']);
            $personOneOffs = array_values(array_filter($oneOffs[$person->id] ?? [], fn (array $item): bool => ! isset($item['encashment_id'])));

            foreach ($encashments->get($person->id, collect()) as $encashment) {
                if (strtoupper($encashment->currency) !== $attributes['currency']) {
                    continue;
                }

                $amount = round((float) $encashment->amount, 2);
                $personOneOffs[] = ['label' => 'Leave paid out: '.LeaveDesk::days((float) $encashment->days).' at '.self::money((float) $encashment->daily_rate).' a day', 'amount' => $amount, 'encashment_id' => $encashment->id];
                $items[] = ['type' => self::ITEM_ENCASHMENT, 'id' => $encashment->id, 'amount' => $amount, 'month' => $encashment->decided_at ?? $end];
            }

            $line = HrPayrollRunLine::query()->firstOrNew(['run_id' => $run->id, 'user_id' => $person->id]);
            $line->fill($attributes);
            $line->one_offs = json_encode($personOneOffs, JSON_THROW_ON_ERROR);
            $line->note = $this->noteFor($noteParts, $line->oneOffItems());
            $line->save();

            if ($items !== []) {
                DB::table(self::ITEMS)->insert(array_map(fn (array $item): array => [
                    'run_id' => $run->id,
                    'run_line_id' => $line->id,
                    'source_type' => $item['type'],
                    'source_id' => $item['id'],
                    'amount' => number_format($item['amount'], 2, '.', ''),
                    'month' => $item['month']->startOfMonth()->toDateString(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ], $items));
            }

            $line->setRelation('user', $person);
            $this->engine->calculateLine($run, $line);
        }
    }

    /**
     * Leaves out people who already have a line in another run of the same month, so nobody is paid by two runs: a
     * company run that takes in its branches and a branch's own run never both pay the same person.
     *
     * @param  Collection<int, User>  $people
     * @return Collection<int, User>
     */
    private function withoutPeopleInOtherRuns(HrPayrollRun $run, Collection $people): Collection
    {
        $elsewhere = HrPayrollRunLine::query()
            ->whereIn('user_id', $people->pluck('id'))
            ->whereHas('run', fn ($other) => $other->where('year', $run->year)->where('month', $run->month)->where('off_cycle_no', 0)->whereKeyNot($run->id))
            ->pluck('user_id');

        return $elsewhere->isEmpty() ? $people : $people->reject(fn (User $person): bool => $elsewhere->contains($person->id))->values();
    }

    /** The first day of the company's earliest payroll run: nothing dated before it is brought forward. */
    private function firstMonth(HrPayrollRun $run): CarbonImmutable
    {
        $first = HrPayrollRun::query()->where('company_id', $run->company_id)->where('off_cycle_no', 0)->orderBy('year')->orderBy('month')->first(['year', 'month']);

        return $first === null ? $run->monthStart() : $first->monthStart()->min($run->monthStart());
    }

    /** ", brought forward from <month>" when the date falls before the run's month. */
    private static function broughtForward(CarbonImmutable $date, CarbonImmutable $start): string
    {
        return $date->lt($start) ? ', brought forward from '.$date->format('F Y') : '';
    }

    /**
     * One person's line, with the working of each figure.
     *
     * @param  Collection<int, HrBonusLine>  $bonusLines
     * @param  Collection<int, HrSettlement>  $settlements
     * @param  Collection<int, EmployeeMovement>  $movements
     * @param  Collection<int, HrExpenseClaim>  $claims  Approved claims paid with salary not taken by another run.
     * @param  Collection<int, HrAttendanceDay>  $overtimeDays  Days of decided approved overtime up to month end.
     * @return array<string, mixed>
     */
    private function lineFor(HrPayrollRun $run, User $person, Collection $bonusLines, Collection $settlements, Collection $movements, Collection $claims, Collection $overtimeDays): array
    {
        $items = [];
        $bands = [];
        $start = $run->monthStart();
        $end = $run->monthEnd();
        $profile = $person->employeeProfile;
        $working = [];
        $notes = [];

        [$parts, $currency, $payNote, $payFrom] = $this->payAt($person, $end, $movements, $run->company?->currency);
        $monthly = round(array_sum($parts), 2);

        if ($payNote !== null) {
            $working[] = $payNote;
        }

        if ($parts === []) {
            $working[] = 'No pay is recorded for '.$end->format('j M Y').'. Record it on the staff file, then gather the lines again.';
            $notes[] = 'no pay on file';
        } else {
            $working[] = 'Monthly pay at '.$end->format('j M Y').': '.implode(' + ', array_map(
                fn (string $part, float $amount): string => $part.' '.self::money($amount), array_keys($parts), $parts,
            )).' = '.$currency.' '.self::money($monthly).'.';
        }

        $changesInMonth = $movements->filter(fn (EmployeeMovement $movement): bool => $movement->effective_on->gte($start));

        foreach ($changesInMonth as $movement) {
            $working[] = 'Pay changes from '.$movement->effective_on->format('j M Y').' ('.$movement->kindLabel().', '.lcfirst(EmployeeMovement::STATUSES[$movement->status] ?? $movement->status).'). The pay at month end is used for the whole month.';
            $notes[] = 'pay changed '.$movement->effective_on->format('j M');
        }

        $joinedThisMonth = $person->employeeProfile?->joined_on !== null && $person->employeeProfile->joined_on->gte($start);

        if ($changesInMonth->isEmpty() && $payFrom !== null && $payFrom->gt($start) && ! $joinedThisMonth) {
            $working[] = 'The pay on file changes from '.$payFrom->format('j M Y').'. The pay at month end is used for the whole month.';
            $notes[] = 'pay changed '.$payFrom->format('j M');
        }

        $daysInMonth = $start->daysInMonth;
        $joined = $profile?->joined_on;
        $left = $profile?->left_on;
        $from = $joined !== null && $joined->gt($start) ? $joined->startOfDay() : $start;
        $to = $left !== null && $left->lt($end) ? $left->startOfDay() : $end;
        $daysPaid = $to->lt($from) ? 0 : (int) $from->diffInDays($to) + 1;
        $gross = round($monthly * $daysPaid / $daysInMonth, 2);

        if ($daysPaid === $daysInMonth) {
            $working[] = 'Employed the whole month: '.$daysPaid.' of '.$daysInMonth.' calendar days paid.';
        } else {
            $why = [];

            if ($joined !== null && $joined->gt($start)) {
                $why[] = 'joined '.$joined->format('j M Y');
                $notes[] = 'joined '.$joined->format('j M');
            }

            if ($left !== null && $left->lt($end)) {
                $why[] = 'last working day '.$left->format('j M Y');
                $notes[] = 'left '.$left->format('j M');
            }

            $working[] = ucfirst(implode(', ', $why)).': '.$daysPaid.' of '.$daysInMonth.' calendar days paid. '
                .self::money($monthly).' × '.$daysPaid.' ÷ '.$daysInMonth.' = '.self::money($gross).'.';
        }

        [$unpaidDays, $overtime, $attendanceNote] = $this->attendance($person, $run->year, $run->month, $start, $end);
        $working[] = $attendanceNote;

        if ($overtime !== null && $overtimeDays->isNotEmpty() && app(self::ATTENDANCE_SETTINGS)->overtimeEligible($person)) {
            $inMonth = $overtimeDays->filter(fn (HrAttendanceDay $day): bool => $day->work_date->gte($start));
            $elsewhere = round($inMonth->where('taken_elsewhere', true)->sum('overtime_approved_minutes') / 60, 2);

            if ($elsewhere > 0) {
                $overtime = max(0.0, round($overtime - $elsewhere, 2));
                $working[] = self::number($elsewhere).' approved overtime hours of this month are already in another run and are left out.';
            }

            foreach ($overtimeDays->where('taken_elsewhere', false) as $day) {
                $hours = round($day->overtime_approved_minutes / 60, 2);

                if ($day->work_date->lt($start)) {
                    $overtime += $hours;
                    $working[] = 'Approved overtime of '.$day->work_date->format('j M Y').': '.self::number($hours).' hours'.self::broughtForward($day->work_date, $start).'.';
                }

                $items[] = ['type' => self::ITEM_OVERTIME, 'id' => $day->id, 'amount' => $hours, 'month' => $day->work_date];
            }

            $overtime = round($overtime, 2);

            if (class_exists(self::OVERTIME_RATES)) {
                $bands = app(self::OVERTIME_RATES)->split($person, $overtimeDays->where('taken_elsewhere', false)->values(), $overtime, $run->company_id);

                if ($bands !== []) {
                    $working[] = 'Overtime by rate: '.implode(', ', array_map(fn (array $band): string => lcfirst($band['label']).' '.self::number($band['hours']).' hours × '.self::number($band['rate']), $bands)).'.';
                }
            }
        }

        if ($unpaidDays > 0) {
            $notes[] = self::number($unpaidDays).' unpaid '.($unpaidDays === 1.0 ? 'day' : 'days');
        }

        $expenses = null;

        if (self::hasExpenses()) {
            $claimCurrency = app(self::EXPENSES)->payCurrency($person, $end);
            $expenses = 0.0;

            foreach ($claims as $claim) {
                $amount = round(self::claimAmount($claim, $claimCurrency), 2);
                $expenses += $amount;
                $items[] = ['type' => self::ITEM_EXPENSE, 'id' => $claim->id, 'amount' => $amount, 'month' => $claim->payment_month];

                if ($claim->payment_month->lt($start)) {
                    $working[] = 'Approved expense claim for the salary of '.$claim->payment_month->format('F Y').': '.$claimCurrency.' '.self::money($amount).self::broughtForward($claim->payment_month, $start).'.';
                }
            }

            $expenses = round($expenses, 2);

            if ($expenses !== 0.0) {
                $working[] = ($expenses > 0 ? 'Approved expense claims to reimburse: ' : 'Cash advance larger than the expenses claimed, to recover: ').$currency.' '.self::money($expenses).'.';
                $notes[] = 'expenses';
            }
        }

        $bonus = 0.0;

        foreach ($bonusLines as $bonusLine) {
            $amount = round((float) $bonusLine->amount, 2);

            if ($amount <= 0) {
                continue;
            }

            if (strtoupper((string) $bonusLine->currency) !== $currency) {
                $working[] = 'Bonus of '.$bonusLine->currency.' '.self::money($amount).' is in another currency and is not included; pay it separately or record it in '.$currency.'.';
                $notes[] = self::OTHER_CURRENCY_NOTE;

                continue;
            }

            $bonus += $amount;
            $items[] = ['type' => self::ITEM_BONUS, 'id' => $bonusLine->id, 'amount' => $amount, 'month' => $bonusLine->run->pay_on];
            $working[] = 'Bonus of '.$bonusLine->run->year.', approved, paid on '.$bonusLine->run->pay_on->format('j M Y').': '.$bonusLine->currency.' '.self::money($amount)
                .self::broughtForward($bonusLine->run->pay_on, $start).'.';
        }

        if ($bonus > 0) {
            $notes[] = 'bonus';
        }

        $settlement = 0.0;

        foreach ($settlements as $final) {
            $net = round((float) $final->net, 2);
            $settlement += $net;
            $items[] = ['type' => self::ITEM_SETTLEMENT, 'id' => $final->id, 'amount' => $net, 'month' => $final->left_on];
            $working[] = 'Final settlement '.($final->reference ?? '').', finalised: net '.$final->currency.' '.self::money($net).self::broughtForward($final->left_on, $start).'.';
        }

        if ($settlements->isNotEmpty()) {
            $notes[] = 'final settlement';
        } elseif ($left !== null && $left->lte($end)) {
            $working[] = 'No finalised final settlement yet for this leaver.';
        }

        return [
            'cost_centre_id' => $profile?->cost_centre_id,
            'employee_no' => $profile?->employee_no,
            'currency' => $currency,
            'basic' => self::cents($parts['basic'] ?? null),
            'housing' => self::cents($parts['housing'] ?? null),
            'transport' => self::cents($parts['transport'] ?? null),
            'other' => self::cents($parts['other'] ?? null),
            'gross' => self::cents($gross),
            'days_in_month' => $daysInMonth,
            'days_paid' => number_format($daysPaid, 2, '.', ''),
            'unpaid_days' => number_format($unpaidDays, 2, '.', ''),
            'overtime_hours' => $overtime === null ? null : number_format($overtime, 2, '.', ''),
            'overtime_bands' => $bands === [] ? null : json_encode($bands, JSON_THROW_ON_ERROR),
            'expenses' => $expenses === null ? null : self::cents($expenses),
            'bonus' => self::cents(round($bonus, 2)),
            'settlement' => self::cents(round($settlement, 2)),
            'working' => json_encode($working, JSON_THROW_ON_ERROR),
            'note_parts' => $notes,
            'items' => $items,
        ];
    }

    /**
     * The monthly pay in force at month end: the latest pay on file, or an approved pay change not yet on the staff
     * file when it starts later than that.
     *
     * @param  Collection<int, EmployeeMovement>  $movements  The person's approved or applied pay changes up to month end.
     * @return array{0: array<string, float>, 1: string, 2: string|null, 3: CarbonImmutable|null}
     */
    private function payAt(User $person, CarbonImmutable $end, Collection $movements, ?string $companyCurrency): array
    {
        $pay = $this->pay->current($person, $end);
        $pending = $movements->where('status', EmployeeMovement::APPROVED)->last();

        if ($pending !== null && $pending->pay() !== null && ($pay === null || $pending->effective_on->gte($pay->effective_on))) {
            $changed = $pending->pay();
            $parts = [];

            foreach (array_keys(EmployeePay::PARTS) as $part) {
                $parts[$part] = round((float) ($changed[$part] ?? 0), 2);
            }

            return [$parts, strtoupper((string) ($changed['currency'] ?? 'USD')), 'The approved pay change from '.$pending->effective_on->format('j M Y').' is not on the staff file yet; its new pay is used.', null];
        }

        if ($pay === null) {
            return [[], strtoupper((string) ($companyCurrency ?: 'USD')), null, null];
        }

        $parts = [];

        foreach (array_keys(EmployeePay::PARTS) as $part) {
            $parts[$part] = round($pay->amount($part), 2);
        }

        return [$parts, strtoupper((string) ($pay->currency ?: 'USD')), null, $pay->effective_on];
    }

    /**
     * Unpaid days and approved overtime of the month, from the Attendance module when it is installed; otherwise
     * unpaid days come from approved leave of unpaid kinds (half-paid leave counts half) and overtime is not available.
     *
     * @return array{0: float, 1: float|null, 2: string}
     */
    private function attendance(User $person, int $year, int $month, CarbonImmutable $start, CarbonImmutable $end): array
    {
        if (self::hasAttendance()) {
            $summary = app(self::ATTENDANCE)->forMonth($person, $year, $month);
            $unpaid = round((float) ($summary['unpaid_leave_days'] ?? 0), 2);
            $overtime = round((float) ($summary['overtime_hours_approved'] ?? 0), 2);

            return [$unpaid, $overtime, 'Attendance: '.self::number((float) ($summary['present_days'] ?? 0)).' of '.(int) ($summary['working_days'] ?? 0).' working days present, '
                .self::number((float) ($summary['unexplained_absence_days'] ?? 0)).' days absent without leave, '.(int) ($summary['late_days'] ?? 0).' late days, '
                .self::number($unpaid).' unpaid leave days, '.self::number($overtime).' approved overtime hours.'];
        }

        [$unpaid, $text] = $this->unpaidLeave($person, $start, $end);

        return [$unpaid, null, $text.' Attendance is not available, so overtime and absences are not shown.'];
    }

    /**
     * Unpaid days from approved leave of unpaid kinds overlapping the month; half-paid leave counts half. A request
     * running past the month counts only its days inside it.
     *
     * @return array{0: float, 1: string} The days and the working in words.
     */
    public function unpaidLeave(User $person, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $rules = $this->leaveTypes->for($person);
        $unpaid = 0.0;
        $parts = [];

        $requests = LeaveRequest::query()
            ->where('user_id', $person->id)
            ->where('status', LeaveStatus::Approved->value)
            ->whereDate('starts_on', '<=', $end->toDateString())
            ->whereDate('ends_on', '>=', $start->toDateString())
            ->orderBy('starts_on')
            ->get();

        foreach ($requests as $request) {
            $paid = $rules[$request->type->value]->paid ?? 'full';

            if ($paid === 'full') {
                continue;
            }

            $days = $request->starts_on->gte($start) && $request->ends_on->lte($end)
                ? (float) $request->days
                : $this->leave->daysFor($person, $request->starts_on->max($start), $request->ends_on->min($end), $request->half_day);
            $counted = $paid === 'half' ? $days / 2 : $days;
            $unpaid += $counted;
            $parts[] = $request->type->label().' '.$request->period().': '.self::number($days).($paid === 'half' ? ' half-paid days count as '.self::number($counted) : ' days');
        }

        $unpaid = round($unpaid, 2);

        return [$unpaid, $parts === [] ? 'No unpaid leave.' : 'Unpaid leave: '.implode('; ', $parts).' = '.self::number($unpaid).' days.'];
    }

    /**
     * @param  list<string>  $parts
     * @param  list<array{label: string, amount: float}>  $oneOffs
     */
    private function noteFor(array $parts, array $oneOffs): ?string
    {
        if ($oneOffs !== []) {
            $parts[] = count($oneOffs).' one-off '.(count($oneOffs) === 1 ? 'line' : 'lines');
        }

        return $parts === [] ? null : ucfirst(implode('; ', $parts)).'.';
    }

    /** @param  list<array{label: string, amount: float}>  $items */
    private function storeOneOffs(HrPayrollRunLine $line, array $items): void
    {
        $line->one_offs = json_encode(array_values($items), JSON_THROW_ON_ERROR);
        $kept = array_filter(explode('; ', rtrim((string) $line->note, '.')), fn (string $part): bool => $part !== '' && ! preg_match('/^\d+ one-off lines?$/i', $part));
        $line->note = $this->noteFor(array_map(fn (string $part): string => lcfirst($part), array_values($kept)), array_values($items));
        $line->save();
    }

    /** A change: the run goes back to draft when it was checked, and whoever changed it becomes its preparer. */
    private function changedBy(HrPayrollRun $run, User $actor): void
    {
        $run->update(['status' => HrPayrollRun::DRAFT, 'prepared_by' => $actor->id, 'checked_by' => null, 'checked_at' => null]);
    }

    private function assertLineOf(HrPayrollRun $run, HrPayrollRunLine $line): void
    {
        if ($line->run_id !== $run->id) {
            throw new LeaveDenied('That line is not part of this run.');
        }
    }

    private function assertOpen(HrPayrollRun $run, User $actor): void
    {
        $this->authorizeRun($run, $actor);

        if (! $run->isOpen()) {
            throw new LeaveDenied('This run has been sent to the provider, so it no longer changes.');
        }
    }

    private function assertNotOwn(HrPayrollRunLine $line, User $actor): void
    {
        if ($line->user_id === $actor->id) {
            throw new LeaveDenied('Someone else in HR, or an administrator, changes your own payroll line.');
        }
    }

    /**
     * Tells the others in HR who look after the company and see its pay, in the bell, that the run waits for a check;
     * HR for the whole group when there is nobody else. Never carries an amount.
     */
    private function askToCheck(HrPayrollRun $run, User $maker): void
    {
        $run->loadMissing('company');

        $checkers = $this->second->approvers($maker, $run->company_id)->filter(fn (User $checker): bool => $this->coversRun($checker, $run));

        if ($checkers->isEmpty()) {
            $checkers = $this->second->approvers($maker, group: true)->filter(fn (User $checker): bool => $this->coversRun($checker, $run));
        }

        foreach ($checkers as $checker) {
            $checker->notify(new HrNotice(
                HrNotice::PAYROLL_CHECK,
                'Payroll of '.$run->company?->name.' for '.$run->period().' is ready to check',
                'Prepared by '.$maker->name.'. Someone other than them, with no line in it, checks it.',
                route('hr.payroll.runs.show', $run),
            ));
        }
    }

    /** Whether a line carries a bonus left out because it is in another currency. */
    public static function hasOtherCurrencyBonus(HrPayrollRunLine $line): bool
    {
        return stripos((string) $line->note, self::OTHER_CURRENCY_NOTE) !== false;
    }

    /**
     * What an approved claim pays in the pay currency, the way the Travel module works it out for payroll: the payable
     * amount, divided by the claim's rate when the claim is in another currency and a rate is kept.
     */
    private static function claimAmount(HrExpenseClaim $claim, string $currency): float
    {
        $amount = (float) $claim->payable;
        $rate = (float) ($claim->rates[$currency] ?? 0);

        return $claim->pay_currency === $currency || $rate <= 0 ? $amount : $amount / $rate;
    }

    public static function money(float $amount): string
    {
        return number_format($amount, 2);
    }

    public static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    private static function cents(?float $amount): ?string
    {
        return $amount === null ? null : number_format($amount, 2, '.', '');
    }
}
