<?php

namespace App\Hr\Org;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Models\EmployeeDependant;
use App\Models\EmployeeProfile;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

/**
 * The parts of a person's staff file kept on its own page: personal details, bank details, and dependants and
 * nominees. HR keeps all of it for the people it looks after; a person keeps only their own dependants. Bank details are encrypted and never go
 * into the audit log.
 */
final class StaffFile
{
    /** The personal details HR sets on the file page. */
    public const PERSONAL_FIELDS = ['title', 'gender', 'marital_status', 'date_of_birth', 'nationality', 'work_email', 'previous_employee_no'];

    public const BANK_FIELDS = ['bank_name', 'bank_account', 'iban', 'bank_routing_code', 'labour_card_no'];

    /** Private contact details: saved with the personal details, kept out of the audit trail. */
    public const CONTACT_FIELDS = ['personal_phone', 'emergency_contact'];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly HrAccess $access,
    ) {}

    /**
     * @param  array<string, mixed>  $input  Any of PERSONAL_FIELDS and CONTACT_FIELDS, and `name` for the full name on the account.
     * @param  bool  $approved  A change request whose decider is already checked, who may be a manager outside HR.
     */
    public function savePersonal(User $person, array $input, User $actor, bool $approved = false): EmployeeProfile
    {
        $approved || $this->authorizeHr($actor, $person);
        $profile = EmployeeProfile::query()->firstOrNew(['user_id' => $person->id]);
        $before = $this->personalFacts($profile) + ['name' => $person->name];
        $this->fill($profile, $input, [...self::PERSONAL_FIELDS, ...self::CONTACT_FIELDS]);
        $profile->save();

        $name = trim((string) ($input['name'] ?? ''));
        if ($name !== '' && $name !== $person->name) {
            $person->forceFill(['name' => $name])->save();
        }

        $this->audit->record('employee_personal_saved', $actor, 'user', $person->id, $before, $this->personalFacts($profile) + ['name' => $person->name]);

        return $profile;
    }

    /**
     * @param  array{bank_name?: string|null, bank_account?: string|null, iban?: string|null, bank_routing_code?: string|null, labour_card_no?: string|null}  $input
     */
    public function saveBank(User $person, array $input, User $actor, bool $approved = false): EmployeeProfile
    {
        $approved || $this->authorizeHr($actor, $person);
        $profile = EmployeeProfile::query()->firstOrNew(['user_id' => $person->id]);
        $this->fill($profile, $input, self::BANK_FIELDS);
        $profile->save();
        $this->audit->record('employee_bank_saved', $actor, 'user', $person->id, null, ['bank_details_set' => $profile->bank_account !== null]);

        return $profile;
    }

    /** A person keeps their own dependants; HR keeps those of the people it looks after. */
    public function canKeepDependants(User $actor, User $person): bool
    {
        return $actor->id === $person->id || $this->access->managesPerson($actor, $person);
    }

    /**
     * Adds a dependant, or changes one.
     *
     * @param  array{name: string, relation: string, date_of_birth?: string|null, is_nominee?: bool|int|string|null}  $input
     */
    public function saveDependant(User $person, ?EmployeeDependant $dependant, array $input, User $actor, bool $approved = false): EmployeeDependant
    {
        $approved || $this->assertKeepsDependants($actor, $person);
        $created = $dependant === null;
        $dependant ??= new EmployeeDependant(['user_id' => $person->id]);
        $dependant->fill([
            'name' => $input['name'],
            'relation' => $input['relation'],
            'date_of_birth' => ($input['date_of_birth'] ?? '') === '' ? null : $input['date_of_birth'],
            'is_nominee' => (bool) ($input['is_nominee'] ?? false),
        ])->save();

        $this->audit->record($created ? 'employee_dependant_added' : 'employee_dependant_changed', $actor, 'user', $person->id, null, [
            'employee_dependant_id' => $dependant->id,
            'relation' => $dependant->relation,
            'is_nominee' => $dependant->is_nominee,
        ]);

        return $dependant;
    }

    public function removeDependant(EmployeeDependant $dependant, User $actor, bool $approved = false): void
    {
        $approved || $this->assertKeepsDependants($actor, $dependant->user()->firstOrFail());
        $this->audit->record('employee_dependant_removed', $actor, 'user', $dependant->user_id, ['employee_dependant_id' => $dependant->id, 'relation' => $dependant->relation, 'is_nominee' => $dependant->is_nominee]);
        $dependant->delete();
    }

    /** HR at all, and for this person. */
    private function authorizeHr(User $actor, User $person): void
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->access->authorizePerson($actor, $person);
    }

    private function assertKeepsDependants(User $actor, User $person): void
    {
        if (! $this->canKeepDependants($actor, $person)) {
            throw new AuthorizationException('Only the person themselves, or HR, keeps their dependants.');
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<string>  $fields
     */
    private function fill(EmployeeProfile $profile, array $input, array $fields): void
    {
        foreach ($fields as $field) {
            if (array_key_exists($field, $input)) {
                $profile->{$field} = $input[$field] === '' ? null : $input[$field];
            }
        }
    }

    /** @return array<string, mixed> */
    private function personalFacts(EmployeeProfile $profile): array
    {
        $facts = [];

        foreach (self::PERSONAL_FIELDS as $field) {
            $value = $profile->{$field};
            $facts[$field] = $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value;
        }

        return $facts;
    }
}
