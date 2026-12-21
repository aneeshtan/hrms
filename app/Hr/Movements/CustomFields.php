<?php

namespace App\Hr\Movements;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\Payroll\PayAccess;
use App\Models\EmployeeCustomValue;
use App\Models\EmployeeProfile;
use App\Models\HrCompany;
use App\Models\HrCustomField;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Throwable;

/**
 * The extra fields HR adds to staff files, such as Emirates ID, PF/UAN, SNILS or CPF. A field can be limited to one
 * country or one company, so a person is shown only the fields that apply where they are employed. Values are
 * encrypted and never go into the audit log; a sensitive field is shown only to HR and the person themselves.
 */
final class CustomFields
{
    public const FIELD_FIELDS = ['label', 'key', 'type', 'options', 'country', 'company_id', 'is_sensitive', 'is_required', 'is_active', 'sort_order'];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly HrAccess $access,
        private readonly PayAccess $payAccess,
    ) {}

    /** @return Collection<int, HrCustomField> Every field, in the order HR gave them. */
    public function all(): Collection
    {
        return HrCustomField::query()->with('company:id,name')->orderBy('sort_order')->orderBy('label')->get();
    }

    /**
     * Adds a field, or changes one. A key is made from the label when none is given, and stays as it is afterwards.
     *
     * @param  array<string, mixed>  $input  Any of FIELD_FIELDS; `options` as a list or as text with one choice a line.
     */
    public function saveField(?HrCustomField $field, array $input, User $actor): HrCustomField
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $created = $field === null;

        if (! $created) {
            $this->authorizeReach($actor, $field->country, $field->company_id);
        }

        $this->authorizeReach(
            $actor,
            array_key_exists('country', $input) ? (($input['country'] ?? null) ?: null) : $field?->country,
            array_key_exists('company_id', $input) ? (($input['company_id'] ?? null) ?: null) : $field?->company_id,
        );
        $field ??= new HrCustomField;
        $before = $created ? null : $field->only(self::FIELD_FIELDS);

        if ($created) {
            $key = Str::limit(Str::slug((string) preg_replace('/[^\pL\pN]+/u', ' ', (string) (($input['key'] ?? '') ?: ($input['label'] ?? ''))), '_'), 40, '');

            if ($key === '') {
                throw new LeaveDenied('Give the field a label in letters or numbers.');
            }

            if (HrCustomField::query()->where('key', $key)->exists()) {
                throw new LeaveDenied('There is already a field with the key "'.$key.'". Use another label or key.');
            }

            $input['key'] = $key;
        } else {
            unset($input['key']);
        }

        if (array_key_exists('options', $input)) {
            $options = is_array($input['options']) ? $input['options'] : preg_split('/\R/', (string) $input['options']);
            $input['options'] = array_values(array_unique(array_filter(array_map(fn (mixed $option): string => trim((string) $option), $options ?: []), fn (string $option): bool => $option !== '')));
        }

        foreach (self::FIELD_FIELDS as $name) {
            if (array_key_exists($name, $input)) {
                $field->{$name} = $input[$name] === '' ? null : $input[$name];
            }
        }

        $field->country = $field->country === null ? null : strtoupper($field->country);

        if ($field->type !== 'choice') {
            $field->options = null;
        } elseif (($field->options ?? []) === []) {
            throw new LeaveDenied('List the choices for this field, one on each line.');
        }

        $field->save();
        $this->audit->record($created ? 'hr_custom_field_added' : 'hr_custom_field_changed', $actor, 'hr_custom_field', $field->id, $before, $field->only(self::FIELD_FIELDS));

        return $field;
    }

    /**
     * A field for one company is HR of that company's to define; for one country, HR of the whole country's; a field
     * for everyone, HR for the whole group's.
     *
     * @throws AuthorizationException
     */
    private function authorizeReach(User $actor, ?string $country, int|string|null $companyId): void
    {
        if ($companyId !== null && $companyId !== '') {
            $this->access->authorizeCompany($actor, (int) $companyId);

            return;
        }

        $this->payAccess->authorizeCountry($actor, $country === null ? null : strtoupper($country));
    }

    /**
     * The active fields that apply to a person: those with no country or company, and those limited to the country
     * or company (or the company a branch belongs to) the person is placed in.
     *
     * @return Collection<int, HrCustomField>
     */
    public function fieldsFor(User $person): Collection
    {
        $companyId = EmployeeProfile::query()->where('user_id', $person->id)->value('company_id');
        $company = $companyId === null ? null : HrCompany::query()->find($companyId);
        $companyIds = array_filter([$company?->id, $company?->parent_id]);

        return HrCustomField::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('label')
            ->get()
            ->filter(fn (HrCustomField $field): bool => ($field->country === null || $field->country === $company?->country)
                && ($field->company_id === null || in_array($field->company_id, $companyIds, true)))
            ->values();
    }

    /**
     * The fields of a person this viewer may see, each with its value: every field for HR and the person
     * themselves, and only the fields not marked sensitive for a manager.
     *
     * @return list<array{field: HrCustomField, value: string|null}>
     */
    public function shownTo(User $viewer, User $person): array
    {
        if (! $this->access->canRead($viewer, $person)) {
            return [];
        }

        $seesSensitive = $viewer->id === $person->id || $this->access->managesPerson($viewer, $person);
        $fields = $this->fieldsFor($person)->filter(fn (HrCustomField $field): bool => $seesSensitive || ! $field->is_sensitive);
        $values = EmployeeCustomValue::query()->where('user_id', $person->id)->whereIn('field_id', $fields->pluck('id'))->get()->keyBy('field_id');

        return $fields->map(fn (HrCustomField $field): array => ['field' => $field, 'value' => $values->get($field->id)?->value])->values()->all();
    }

    /**
     * Saves a person's values, HR only. Fields that do not apply to the person are ignored; a blank value clears
     * the field unless it is required.
     *
     * @param  array<int|string, mixed>  $values  Value by field id.
     */
    public function saveValues(User $person, array $values, User $actor): int
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->access->authorizePerson($actor, $person);
        $clean = [];

        foreach ($this->fieldsFor($person) as $field) {
            if (! array_key_exists($field->id, $values)) {
                continue;
            }

            $value = trim((string) ($values[$field->id] ?? ''));

            if ($value === '') {
                if ($field->is_required) {
                    throw new LeaveDenied($field->label.' is required.');
                }

                $clean[$field->id] = null;

                continue;
            }

            $clean[$field->id] = $this->checked($field, $value);
        }

        foreach ($clean as $fieldId => $value) {
            if ($value === null) {
                EmployeeCustomValue::query()->where('user_id', $person->id)->where('field_id', $fieldId)->delete();
            } else {
                EmployeeCustomValue::query()->updateOrCreate(['user_id' => $person->id, 'field_id' => $fieldId], ['value' => $value]);
            }
        }

        $this->audit->record('employee_custom_values_saved', $actor, 'user', $person->id, null, ['field_ids' => array_keys($clean)]);

        return count($clean);
    }

    private function checked(HrCustomField $field, string $value): string
    {
        if (mb_strlen($value) > 200) {
            throw new LeaveDenied($field->label.' is too long. Keep it under 200 characters.');
        }

        if ($field->type === 'number' && ! is_numeric($value)) {
            throw new LeaveDenied($field->label.' must be a number.');
        }

        if ($field->type === 'choice' && ! in_array($value, $field->options ?? [], true)) {
            throw new LeaveDenied('Choose one of the listed values for '.$field->label.'.');
        }

        if ($field->type === 'date') {
            try {
                return CarbonImmutable::parse($value)->toDateString();
            } catch (Throwable) {
                throw new LeaveDenied($field->label.' must be a date.');
            }
        }

        return $value;
    }
}
