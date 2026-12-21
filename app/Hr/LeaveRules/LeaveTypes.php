<?php

namespace App\Hr\LeaveRules;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveType;
use App\Hr\Org\Organisation;
use App\Models\HrCompany;
use App\Models\HrLeaveType;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * The kinds of leave each person may ask for. The six built-in kinds are always there; HR adds kinds for a country or
 * a company, or enters a row with a built-in key to change that kind's rules there. Only confirmed, active rows count.
 * When several rows share a key, the one for the person's company wins over the one for their country, which wins
 * over one for everyone.
 */
final class LeaveTypes
{
    public const FIELDS = [
        'key', 'label', 'country', 'company_id', 'counting', 'allowance_days', 'paid', 'needs_balance', 'gender',
        'min_service_months', 'max_days', 'needs_attachment', 'attachment_over_days', 'half_day_allowed', 'status', 'is_active',
        'encashable', 'encash_max_days',
    ];

    /** @var Collection<int, HrLeaveType>|null The confirmed, active rows, read once per instance. */
    private ?Collection $offered = null;

    public function __construct(
        private readonly Organisation $organisation,
        private readonly AuditLogger $audit,
        private readonly RulesAccess $rulesAccess,
    ) {}

    /**
     * The kinds of leave open to a person, by key: the built-in ones first, then HR's own in name order.
     *
     * @return array<string, LeaveRule>
     */
    public function for(User $person): array
    {
        return $this->covering($this->organisation->companyOf($person));
    }

    /**
     * The kinds of leave everyone has wherever they work, by key: what a person with no company may ask for.
     *
     * @return array<string, LeaveRule>
     */
    public function general(): array
    {
        return $this->covering(null);
    }

    /** @return array<string, LeaveRule> */
    private function covering(?HrCompany $company): array
    {
        $rules = [];

        foreach (LeaveType::cases() as $type) {
            $rules[$type->value] = LeaveRule::builtIn($type);
        }

        $best = [];

        foreach ($this->offered() as $row) {
            $weight = $this->weight($row, $company);

            if ($weight !== null && $weight > ($best[$row->key]['weight'] ?? -1)) {
                $best[$row->key] = ['weight' => $weight, 'row' => $row];
            }
        }

        $custom = [];

        foreach ($best as $key => $match) {
            if (isset($rules[$key])) {
                $rules[$key] = LeaveRule::fromRow($match['row']);
            } else {
                $custom[$key] = LeaveRule::fromRow($match['row']);
            }
        }

        uasort($custom, fn (LeaveRule $a, LeaveRule $b): int => strcasecmp($a->label, $b->label));

        return $rules + $custom;
    }

    /** Drops what this instance remembers, so the next lookup reads the kinds of leave and the companies again. */
    public function forget(): void
    {
        $this->offered = null;
        $this->organisation->forget();
    }

    public function find(User $person, string $key): ?LeaveRule
    {
        return $this->for($person)[$key] ?? null;
    }

    /**
     * Every row HR entered, drafts included, for the Leave rules page.
     *
     * @return Collection<int, HrLeaveType>
     */
    public function all(): Collection
    {
        return HrLeaveType::query()->with('company:id,name')->orderByRaw('country is null desc')->orderBy('country')->orderBy('label')->get();
    }

    /**
     * Adds a kind of leave, or changes one. A kind for everyone is HR for the whole group's to change, a kind for a
     * country or company that of HR who look after all of it (RulesAccess), both where it applied and where it will.
     *
     * @param  array<string, mixed>  $input  Any of FIELDS.
     *
     * @throws AuthorizationException when the kind applies outside the people the actor looks after
     */
    public function save(?HrLeaveType $type, array $input, User $actor): HrLeaveType
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);

        if ($type?->exists) {
            $this->rulesAccess->authorizeRule($actor, $type->country, $type->company_id);
        }

        $type ??= new HrLeaveType;
        $created = ! $type->exists;
        $before = $created ? null : $type->only(self::FIELDS);
        $input = array_map(fn (mixed $value): mixed => $value === '' ? null : $value, $input);

        foreach (self::FIELDS as $field) {
            if (array_key_exists($field, $input)) {
                $type->{$field} = $input[$field];
            }
        }

        $type->key = strtolower((string) $type->key);
        $type->country = $type->country === null ? null : strtoupper($type->country);

        if ($type->company_id !== null) {
            $company = HrCompany::query()->find($type->company_id);

            if ($company === null) {
                throw new LeaveDenied('Choose a company from the list.');
            }

            $type->country = $company->country;
        }

        $this->rulesAccess->authorizeRule($actor, $type->country, $type->company_id);

        if ($type->key === LeaveType::CompOff->value && $type->allowance_days !== null) {
            throw new LeaveDenied('Comp off has no yearly allowance: its balance is the credit people earn by working on a day off.');
        }

        $twin = HrLeaveType::query()
            ->where('key', $type->key)
            ->when($type->country === null, fn ($query) => $query->whereNull('country'), fn ($query) => $query->where('country', $type->country))
            ->when($type->company_id === null, fn ($query) => $query->whereNull('company_id'), fn ($query) => $query->where('company_id', $type->company_id))
            ->when($type->exists, fn ($query) => $query->whereKeyNot($type->id))
            ->exists();

        if ($twin) {
            throw new LeaveDenied('"'.$type->key.'" is already entered for that country or company. Change that one instead.');
        }

        $type->save();
        $this->offered = null;
        $this->audit->record('hr_leave_type_'.($created ? 'added' : 'changed'), $actor, 'hr_leave_type', $type->id, $before, $type->only(self::FIELDS));

        return $type;
    }

    /** @return Collection<int, HrLeaveType> */
    private function offered(): Collection
    {
        return $this->offered ??= HrLeaveType::query()->where('status', HrLeaveType::CONFIRMED)->where('is_active', true)->orderBy('id')->get();
    }

    /** How closely a row fits a person's company: 2 for the company (or its parent), 1 for the country, 0 for everyone, null when it does not apply. */
    private function weight(HrLeaveType $row, ?HrCompany $company): ?int
    {
        if ($row->company_id !== null) {
            return $company !== null && in_array($row->company_id, [$company->id, $company->parent_id], true) ? 2 : null;
        }

        if ($row->country !== null) {
            return $company !== null && $company->country === $row->country ? 1 : null;
        }

        return 0;
    }
}
