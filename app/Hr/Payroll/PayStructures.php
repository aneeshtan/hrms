<?php

namespace App\Hr\Payroll;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\OwnRecord;
use App\Models\HrPayComponent;
use App\Models\HrPayStructure;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * A person's salary structure. Basic, housing, transport and other allowance stay where they have always been, on the
 * staff file's pay (with its history and pay changes through movements), so there is one place for them. The
 * structure adds the amounts of the company's other fixed components (a phone allowance, a fixed accommodation
 * deduction, an employer cost) and which percentage components do not apply to the person. A change is a new row from a
 * date; the rows before it stay as the history. Only HR who does HR for the person and sees their pay records one, and
 * never their own after launch. Amounts never go into the audit log.
 */
final class PayStructures
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PayAccess $payAccess,
        private readonly PayComponents $components,
        private readonly OwnRecord $ownRecord,
    ) {}

    /** The structure in force on a date (today when none is given). */
    public function at(User $person, ?CarbonInterface $asAt = null): ?HrPayStructure
    {
        return HrPayStructure::query()
            ->where('user_id', $person->id)
            ->whereDate('effective_on', '<=', ($asAt ?? LeaveDesk::today())->toDateString())
            ->orderByDesc('effective_on')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Every structure of a person, newest first.
     *
     * @return Collection<int, HrPayStructure>
     */
    public function history(User $person): Collection
    {
        return HrPayStructure::query()->where('user_id', $person->id)->with('creator:id,name')->orderByDesc('effective_on')->orderByDesc('id')->get();
    }

    /**
     * The components a person's structure can hold: their company's fixed monthly components other than the parts of
     * pay on the staff file, and its percentage components (which apply unless switched off).
     *
     * @return Collection<int, HrPayComponent>
     */
    public function componentsFor(User $person): Collection
    {
        $companyId = $person->employeeProfile?->company_id;

        if ($companyId === null) {
            return collect();
        }

        return $this->components->forCompany($companyId)
            ->filter(fn (HrPayComponent $component): bool => $component->isPersonal() || in_array($component->method, [HrPayComponent::PERCENT_OF_BASIC, HrPayComponent::PERCENT_OF_GROSS], true))
            ->values();
    }

    /**
     * Records a person's structure from a date on.
     *
     * @param  array{effective_on: string, currency: string, amounts?: array<string, float|int|string|null>, off?: list<string>|null, reason: string}  $input
     */
    public function record(User $person, array $input, User $actor): HrPayStructure
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->payAccess->authorizePerson($actor, $person);

        if (! $this->ownRecord->mayKeep($actor, $person)) {
            throw new LeaveDenied('Someone else in HR records your own pay structure.');
        }

        $components = $this->componentsFor($person)->keyBy('code');

        if ($components->isEmpty()) {
            throw new LeaveDenied('Place '.$person->name.' in a company first: the components come from the company.');
        }

        $amounts = [];

        foreach ((array) ($input['amounts'] ?? []) as $code => $amount) {
            $component = $components->get((string) $code);

            if ($component === null || ! $component->isPersonal()) {
                throw new LeaveDenied('That component is not one of the company\'s fixed monthly components.');
            }

            if ($amount !== null && $amount !== '' && (float) $amount > 0) {
                $amounts[(string) $code] = round((float) $amount, 2);
            }
        }

        $off = [];

        foreach ((array) ($input['off'] ?? []) as $code) {
            $component = $components->get((string) $code);

            if ($component === null || $component->isPersonal()) {
                throw new LeaveDenied('Only a percentage component can be switched off for a person.');
            }

            $off[] = (string) $code;
        }

        $structure = new HrPayStructure([
            'user_id' => $person->id,
            'effective_on' => $input['effective_on'],
            'currency' => strtoupper($input['currency']),
            'reason' => mb_substr(trim($input['reason']), 0, 200),
            'created_by' => $actor->id,
        ]);
        $structure->setLines($amounts, array_values(array_unique($off)));
        $structure->save();

        $this->audit->record('hr_pay_structure_recorded', $actor, 'user', $person->id, null, [
            'hr_pay_structure_id' => $structure->id,
            'effective_on' => $structure->effective_on->toDateString(),
            'components' => array_keys($amounts),
            'off' => $off,
            'reason' => $structure->reason,
        ]);

        return $structure;
    }
}
