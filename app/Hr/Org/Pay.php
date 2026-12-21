<?php

namespace App\Hr\Org;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\OwnRecord;
use App\Models\EmployeePay;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * What people are paid. Pay is never edited: a change is recorded as a new row from a date on, so the rows are the
 * history. Only HR sees or records pay; a person sees their own current pay. The amounts never go into the audit log,
 * but each time HR opens someone else's pay or bank details is recorded there.
 */
final class Pay
{
    public const VIEWED = 'hr_sensitive_viewed';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly HrAccess $access,
        private readonly OwnRecord $ownRecord,
    ) {}

    /** The pay in force on a date (today when none is given): the latest one starting on or before it. */
    public function current(User $person, ?CarbonInterface $asAt = null): ?EmployeePay
    {
        return EmployeePay::query()
            ->where('user_id', $person->id)
            ->whereDate('effective_on', '<=', ($asAt ?? LeaveDesk::today())->toDateString())
            ->orderByDesc('effective_on')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Every pay row of a person, newest first, including pay that starts in the future.
     *
     * @return Collection<int, EmployeePay>
     */
    public function history(User $person): Collection
    {
        return EmployeePay::query()
            ->where('user_id', $person->id)
            ->with('creator:id,name')
            ->orderByDesc('effective_on')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * A person sees their own pay and bank details. HR for the whole group sees everyone's; HR or a manager holding a
     * grant sees the pay of the people their grant covers only when the grant says so. A reporting manager does not.
     */
    public function canSee(User $actor, User $person): bool
    {
        return $actor->id === $person->id || $this->access->seesPayOf($actor, $person);
    }

    /**
     * Records a person's pay from a date on. HR for the person only. Their own only before launch; after it their
     * manager approves it.
     *
     * @param  array{effective_on: string, basic: int|float|string, currency?: string|null, housing?: int|float|string|null, transport?: int|float|string|null, other?: int|float|string|null, reason?: string|null}  $input
     */
    public function record(User $person, array $input, User $actor, bool $approved = false): EmployeePay
    {
        if (! $approved) {
            Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
            $this->access->authorizePerson($actor, $person);
        }

        if (! $this->ownRecord->mayKeep($actor, $person)) {
            throw new LeaveDenied('Ask for a change to your own pay on My file. Your manager approves it.');
        }

        $pay = new EmployeePay([
            'user_id' => $person->id,
            'effective_on' => $input['effective_on'],
            'currency' => strtoupper((string) (($input['currency'] ?? null) ?: 'USD')),
            'reason' => ($input['reason'] ?? '') === '' ? null : $input['reason'],
            'created_by' => $actor->id,
        ]);

        foreach (array_keys(EmployeePay::PARTS) as $part) {
            $pay->{$part} = number_format((float) ($input[$part] ?? 0), 2, '.', '');
        }

        $pay->save();

        $this->audit->record('employee_pay_recorded', $actor, 'user', $person->id, null, [
            'employee_pay_id' => $pay->id,
            'effective_on' => $pay->effective_on->toDateString(),
            'reason' => $pay->reason,
        ]);

        return $pay;
    }

    /**
     * Notes in the audit log that someone opened another person's pay or bank details. Opening your own is not noted.
     *
     * @param  list<string>  $what  What was shown, e.g. ['pay', 'bank'].
     */
    public function noteViewed(User $actor, User $person, array $what = ['pay', 'bank']): void
    {
        if ($actor->id !== $person->id) {
            $this->audit->record(self::VIEWED, $actor, 'user', $person->id, null, null, ['shown' => $what]);
        }
    }
}
