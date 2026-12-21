<?php

namespace App\Hr\LeaveRules;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\Org\Pay;
use App\Hr\Payroll\PayAccess;
use App\Hr\Rewards\SecondPerson;
use App\Models\HrCompany;
use App\Models\HrLeaveEncashment;
use App\Models\LeaveAdjustment;
use App\Models\User;
use App\Notifications\HrNotice;
use App\Settings\SettingsStore;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Leave paid out instead of taken. Only a kind of leave HR marked "can be paid out" qualifies. HR who look after the
 * person and see their pay record the days, up to what the person has left of that leave this year and the most the
 * kind allows to be paid out in a year; someone else in HR approves it (App\Hr\Rewards\SecondPerson). On approval the
 * days come off the balance (an adjustment of the "encashment" kind) and the amount is paid as a one-off line of the
 * company's next pay run.
 *
 * The amount is the days × the daily rate, the monthly basic in force ÷ 30, or ÷ the divisor the company set. A final
 * settlement keeps working as before: it pays out what is left of the balance, so days already paid out are not paid
 * twice. Amounts never go into the audit log.
 */
final class LeaveEncashments
{
    public const SETTING = 'hr_encashment';

    public const DEFAULT_DIVISOR = 30;

    public function __construct(
        private readonly HrAccess $access,
        private readonly PayAccess $payAccess,
        private readonly LeaveTypes $types,
        private readonly LeaveDesk $desk,
        private readonly Pay $pay,
        private readonly SecondPerson $second,
        private readonly SettingsStore $settings,
        private readonly AuditLogger $audit,
    ) {}

    /** The days a month of basic pay is divided by for a company: its own figure, else 30. */
    public function divisorFor(?int $companyId): int
    {
        $saved = (array) ($this->settings->get(self::SETTING, [])['companies'] ?? []);

        return max(1, (int) ($saved[(string) $companyId] ?? self::DEFAULT_DIVISOR));
    }

    /** HR who work with the company's pay sets its divisor, or clears it with null to go back to 30. */
    public function saveDivisor(HrCompany $company, ?int $divisor, User $actor): void
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->payAccess->authorizeCompany($actor, $company);

        if ($divisor !== null && ($divisor < 20 || $divisor > 31)) {
            throw new LeaveDenied('The daily rate divides the monthly basic by a number of days between 20 and 31.');
        }

        $saved = (array) $this->settings->get(self::SETTING, []);
        $companies = (array) ($saved['companies'] ?? []);
        $before = $companies[(string) $company->id] ?? null;

        if ($divisor === null) {
            unset($companies[(string) $company->id]);
        } else {
            $companies[(string) $company->id] = $divisor;
        }

        $this->settings->set(self::SETTING, ['companies' => $companies], $actor);
        $this->audit->record('hr_encashment_divisor_saved', $actor, 'hr_company', $company->id, ['divisor' => $before], ['divisor' => $divisor]);
    }

    /**
     * The kinds of leave the person can have paid out, with what they have left this year.
     *
     * @return array<string, array{label: string, left: float, cap: float|null}>
     */
    public function optionsFor(User $person, int $year): array
    {
        $balance = $this->desk->balance($person, $year);
        $options = [];

        foreach ($this->types->for($person) as $key => $rule) {
            if ($rule->encashable && isset($balance[$key])) {
                $options[$key] = ['label' => $rule->label, 'left' => $this->left($person, $key, $year, $balance), 'cap' => $rule->encashMaxDays];
            }
        }

        return $options;
    }

    /** Records days to pay out, waiting for someone else to approve. */
    public function record(User $person, string $leaveType, float $days, int $year, ?string $note, User $actor): HrLeaveEncashment
    {
        $this->assertMayRecord($actor, $person);
        $person->loadMissing('employeeProfile');
        $rule = $this->types->find($person, $leaveType);

        if ($rule === null || ! $rule->encashable) {
            throw new LeaveDenied('That kind of leave cannot be paid out. Mark it "can be paid out" on Leave rules first.');
        }

        if ($days <= 0 || fmod($days * 2, 1.0) !== 0.0) {
            throw new LeaveDenied('Pay out whole or half days.');
        }

        $this->assertWithinLimits($person, $leaveType, $days, $year, $rule);

        $pay = $this->pay->current($person);

        if ($pay === null || (float) $pay->basic <= 0) {
            throw new LeaveDenied($person->name.' has no basic pay on file, so the daily rate cannot be worked out.');
        }

        $companyId = $person->employeeProfile?->company_id;
        $divisor = $this->divisorFor($companyId);
        $daily = round((float) $pay->basic / $divisor, 2);

        $encashment = HrLeaveEncashment::query()->create([
            'user_id' => $person->id,
            'company_id' => $companyId,
            'leave_type' => $leaveType,
            'year' => $year,
            'days' => number_format($days, 1, '.', ''),
            'daily_rate' => number_format($daily, 2, '.', ''),
            'amount' => number_format(round($daily * $days, 2), 2, '.', ''),
            'currency' => strtoupper((string) ($pay->currency ?: 'USD')),
            'divisor' => $divisor,
            'note' => $note === null ? null : mb_substr(trim($note), 0, 200),
            'status' => HrLeaveEncashment::PENDING,
            'created_by' => $actor->id,
        ]);

        $this->audit->record('hr_leave_encashment_recorded', $actor, 'hr_leave_encashment', $encashment->id, null, [
            'user_id' => $person->id, 'leave_type' => $leaveType, 'year' => $year, 'days' => $days, 'divisor' => $divisor,
        ]);
        $this->second->ask($actor, 'Leave paid out for '.$person->name.' waits for approval', route('hr.leave-rules.index').'#encashments', $person);

        return $encashment;
    }

    /** Someone other than who recorded it approves or declines it. Approval takes the days off the balance. */
    public function decide(HrLeaveEncashment $encashment, User $actor, bool $approve): HrLeaveEncashment
    {
        $person = $encashment->user ?? throw new LeaveDenied('That person is no longer here.');
        $this->second->assertMayApprove($encashment->created_by, $actor, 'this leave encashment', $person);
        $this->payAccess->authorizePerson($actor, $person);

        if ($encashment->status !== HrLeaveEncashment::PENDING) {
            throw new LeaveDenied('This encashment is already decided.');
        }

        DB::transaction(function () use ($encashment, $actor, $approve, $person): void {
            $encashment = HrLeaveEncashment::query()->lockForUpdate()->findOrFail($encashment->id);

            if ($approve) {
                $rule = $this->types->find($person, $encashment->leave_type);

                if ($rule === null || ! $rule->encashable) {
                    throw new LeaveDenied('That kind of leave can no longer be paid out.');
                }

                $this->assertWithinLimits($person, $encashment->leave_type, (float) $encashment->days, $encashment->year, $rule, $encashment->id);

                $adjustment = LeaveAdjustment::query()->create([
                    'user_id' => $person->id,
                    'year' => $encashment->year,
                    'type' => $encashment->leave_type,
                    'kind' => LeaveAdjustment::KIND_ENCASHMENT,
                    'days' => -1 * (float) $encashment->days,
                    'note' => 'Paid out instead of taken',
                    'status' => LeaveAdjustment::APPROVED,
                    'created_by' => $actor->id,
                ]);
            }

            $encashment->update([
                'status' => $approve ? HrLeaveEncashment::APPROVED : HrLeaveEncashment::DECLINED,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'adjustment_id' => $adjustment->id ?? null,
            ]);
        });

        $encashment->refresh();
        $this->audit->record('hr_leave_encashment_'.($approve ? 'approved' : 'declined'), $actor, 'hr_leave_encashment', $encashment->id, ['status' => HrLeaveEncashment::PENDING], [
            'user_id' => $person->id, 'status' => $encashment->status, 'days' => (float) $encashment->days,
        ]);

        $title = LeaveDesk::days((float) $encashment->days).' of leave paid out: '.($approve ? 'approved' : 'declined');
        $body = $approve ? 'The days come off your balance and are paid with your next salary.' : 'Nothing changes on your balance.';

        foreach (array_unique(array_filter([$person->id, $encashment->created_by])) as $userId) {
            User::query()->find($userId)?->notify(new HrNotice(HrNotice::ENCASHMENT_DECIDED, $title, $body, route('hr.leave-rules.index').'#encashments'));
        }

        return $encashment;
    }

    /**
     * Encashments of the people whose pay the actor works with: those waiting first, then the latest decided.
     *
     * @return Collection<int, HrLeaveEncashment>
     */
    public function listFor(User $actor, int $limit = 50): Collection
    {
        $scope = $this->payAccess->scope($actor);

        if ($scope->isEmpty()) {
            return collect();
        }

        return $scope->constrainByUser(HrLeaveEncashment::query())
            ->with(['user:id,name', 'creator:id,name'])
            ->orderByRaw('case when status = ? then 0 else 1 end', [HrLeaveEncashment::PENDING])
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /** HR with Manage HR who look after the person and see their pay; never their own. */
    public function mayRecord(User $actor, User $person): bool
    {
        return $actor->id !== $person->id && $this->access->managesPerson($actor, $person) && $this->payAccess->coversPerson($actor, $person);
    }

    private function assertMayRecord(User $actor, User $person): void
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);

        if ($actor->id === $person->id) {
            throw new LeaveDenied('Someone else in HR records leave paid out to you.');
        }

        $this->access->authorizePerson($actor, $person);
        $this->payAccess->authorizePerson($actor, $person);
    }

    /** Refuses more days than the person has left of the leave this year, or more than the kind allows paid out in a year. */
    private function assertWithinLimits(User $person, string $leaveType, float $days, int $year, LeaveRule $rule, ?int $except = null): void
    {
        $balance = $this->desk->balance($person, $year);

        if (! isset($balance[$leaveType])) {
            throw new LeaveDenied($rule->label.' has no balance for '.$year.', so nothing can be paid out.');
        }

        $left = $this->left($person, $leaveType, $year, $balance, $except);

        if ($days > $left) {
            throw new LeaveDenied($person->name.' has '.LeaveDesk::days(max(0.0, $left)).' of '.$rule->label.' left to pay out in '.$year.'.');
        }

        if ($rule->encashMaxDays !== null) {
            $already = (float) HrLeaveEncashment::query()->where('user_id', $person->id)->where('leave_type', $leaveType)->where('year', $year)
                ->whereIn('status', [HrLeaveEncashment::PENDING, HrLeaveEncashment::APPROVED])
                ->when($except !== null, fn ($query) => $query->whereKeyNot($except))
                ->sum('days');

            if ($already + $days > $rule->encashMaxDays) {
                throw new LeaveDenied('At most '.LeaveDesk::days($rule->encashMaxDays).' of '.$rule->label.' can be paid out in a year; '.LeaveDesk::days($already).' already are or wait for approval.');
            }
        }
    }

    /**
     * What is left to pay out: the balance available less days waiting for approval to be paid out.
     *
     * @param  array<string, array{available: float}>  $balance
     */
    private function left(User $person, string $leaveType, int $year, array $balance, ?int $except = null): float
    {
        $waiting = (float) HrLeaveEncashment::query()->where('user_id', $person->id)->where('leave_type', $leaveType)->where('year', $year)
            ->where('status', HrLeaveEncashment::PENDING)
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))
            ->sum('days');

        return round((float) ($balance[$leaveType]['available'] ?? 0) - $waiting, 1);
    }
}
