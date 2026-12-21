<?php

namespace App\Hr\Rewards;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\OwnRecord;
use App\Hr\Payroll\PayAccess;
use App\Models\EmployeeBenefit;
use App\Models\HrBenefit;
use App\Models\HrGrade;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * The allowances and benefits catalogue (child education, leave travel, SIM, medical cover…) and who is enrolled in
 * what. A benefit may be for one country and a range of grades; a person is enrolled only when they fit it. HR keeps
 * the catalogue and the enrolments, never their own. A person's amount is encrypted; amounts never go into the audit log.
 */
final class Benefits
{
    /** @var array<int, int>|null */
    private ?array $order = null;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly OwnRecord $ownRecord,
        private readonly PayAccess $payAccess,
    ) {}

    /**
     * @param  array{name: string, description?: string|null, country?: string|null, grade_from_id?: int|null, grade_to_id?: int|null, amount?: float|string|null, is_limit?: bool, currency: string, frequency: string, is_active?: bool}  $input
     */
    public function save(?HrBenefit $benefit, array $input, User $actor): HrBenefit
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);

        if ($benefit !== null) {
            $this->payAccess->authorizeCountry($actor, $benefit->country);
        }

        $this->payAccess->authorizeCountry($actor, ($input['country'] ?? null) ? strtoupper((string) $input['country']) : null);

        $benefit ??= new HrBenefit;
        $benefit->fill([
            'name' => $input['name'],
            'description' => ($input['description'] ?? null) ?: null,
            'country' => ($input['country'] ?? null) ? strtoupper((string) $input['country']) : null,
            'grade_from_id' => ($input['grade_from_id'] ?? null) ?: null,
            'grade_to_id' => ($input['grade_to_id'] ?? null) ?: null,
            'amount' => ($input['amount'] ?? null) === null || $input['amount'] === '' ? null : number_format((float) $input['amount'], 2, '.', ''),
            'is_limit' => (bool) ($input['is_limit'] ?? false),
            'currency' => strtoupper($input['currency']),
            'frequency' => $input['frequency'],
            'is_active' => (bool) ($input['is_active'] ?? true),
        ])->save();

        $this->audit->record('hr_benefit_saved', $actor, 'hr_benefit', $benefit->id, null, ['name' => $benefit->name, 'country' => $benefit->country, 'is_active' => $benefit->is_active]);

        return $benefit;
    }

    /**
     * Whether a person fits a benefit: the country of their company and their grade. Null when they do, otherwise why not.
     */
    public function whyNot(User $person, HrBenefit $benefit): ?string
    {
        $profile = $person->employeeProfile;
        $country = $profile?->company?->country;

        if ($benefit->country !== null && $benefit->country !== $country) {
            return $benefit->name.' is for people employed in '.$benefit->country.'.';
        }

        if ($benefit->grade_from_id === null && $benefit->grade_to_id === null) {
            return null;
        }

        $grade = $profile?->grade;

        if ($grade === null) {
            return $benefit->name.' depends on the grade, and '.$person->name.' has none.';
        }

        $from = $benefit->gradeFrom;
        $to = $benefit->gradeTo;

        if (($from !== null && $this->rank($grade) < $this->rank($from)) || ($to !== null && $this->rank($grade) > $this->rank($to))) {
            return $person->name.'\'s grade '.$grade->code.' is outside the grades '.$benefit->name.' is for.';
        }

        return null;
    }

    /**
     * Enrols a person. A fixed benefit gives its own amount; a limit caps what is entered.
     *
     * @param  array{amount?: float|string|null, starts_on: string, note?: string|null}  $input
     */
    public function enrol(User $person, HrBenefit $benefit, array $input, User $actor): EmployeeBenefit
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->payAccess->authorizePerson($actor, $person);

        if (! $this->ownRecord->mayKeep($actor, $person)) {
            throw new LeaveDenied('Someone else in HR, or an administrator, enrols you.');
        }

        if (! $benefit->is_active) {
            throw new LeaveDenied($benefit->name.' is no longer offered.');
        }

        $person->loadMissing(['employeeProfile.company', 'employeeProfile.grade']);
        $benefit->loadMissing(['gradeFrom', 'gradeTo']);
        $why = $this->whyNot($person, $benefit);

        if ($why !== null) {
            throw new LeaveDenied($why);
        }

        $entered = ($input['amount'] ?? null) === null || $input['amount'] === '' ? null : (float) $input['amount'];
        $amount = $benefit->is_limit || $benefit->amount === null ? $entered : (float) $benefit->amount;

        if ($benefit->is_limit && $benefit->amount !== null && $entered !== null && $entered > (float) $benefit->amount) {
            throw new LeaveDenied($benefit->name.' is limited to '.$benefit->currency.' '.number_format((float) $benefit->amount, 2).'.');
        }

        $enrolment = EmployeeBenefit::query()->create([
            'user_id' => $person->id,
            'benefit_id' => $benefit->id,
            'amount' => $amount === null ? null : number_format($amount, 2, '.', ''),
            'currency' => $benefit->currency,
            'starts_on' => $input['starts_on'],
            'note' => ($input['note'] ?? null) ?: null,
            'created_by' => $actor->id,
        ]);

        $this->audit->record('employee_benefit_enrolled', $actor, 'user', $person->id, null, ['benefit_id' => $benefit->id, 'starts_on' => $enrolment->starts_on->toDateString()]);

        return $enrolment;
    }

    public function end(EmployeeBenefit $enrolment, string $endsOn, User $actor): EmployeeBenefit
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->payAccess->authorizePerson($actor, $enrolment->user()->firstOrFail());

        if (! $this->ownRecord->mayKeep($actor, $enrolment->user_id)) {
            throw new LeaveDenied('Someone else in HR, or an administrator, changes your own benefits.');
        }

        if ($endsOn < $enrolment->starts_on->toDateString()) {
            throw new LeaveDenied('The end cannot be before the start.');
        }

        $enrolment->update(['ends_on' => $endsOn]);
        $this->audit->record('employee_benefit_ended', $actor, 'user', $enrolment->user_id, null, ['benefit_id' => $enrolment->benefit_id, 'ends_on' => $endsOn]);

        return $enrolment;
    }

    /**
     * A person's enrolments that have not ended, with their benefit.
     *
     * @return Collection<int, EmployeeBenefit>
     */
    public function of(User $person): Collection
    {
        $today = LeaveDesk::today()->toDateString();

        return EmployeeBenefit::query()
            ->where('user_id', $person->id)
            ->where(fn ($query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today))
            ->with('benefit')
            ->orderBy('starts_on')
            ->get();
    }

    /** The place of a grade in the order HR gave the grades, lowest first. */
    private function rank(HrGrade $grade): int
    {
        $this->order ??= HrGrade::query()->orderBy('sort_order')->orderBy('code')->pluck('id')->flip()->all();

        return (int) ($this->order[$grade->id] ?? 0);
    }
}
