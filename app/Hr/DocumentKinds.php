<?php

namespace App\Hr;

use App\Audit\AuditLogger;
use App\Hr\Access\HrScopes;
use App\Models\HrCompany;
use App\Models\HrDocumentKind;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The kinds of identity and work document HR keeps an expiry date for, read from hr_document_kinds: kinds for
 * everywhere, which group HR looks after, and kinds for one country, which HR for that whole country looks after.
 * A person is offered the kinds for everywhere and those of the country their company is in.
 *
 * The DocumentKind enum still names the kinds a document can be saved as. A kind added here that the enum does not
 * know is listed and alerted on, but cannot be saved on a document until the document models read the kind as text.
 */
final class DocumentKinds
{
    /** @var Collection<int, HrDocumentKind>|null */
    private ?Collection $all = null;

    public function __construct(
        private readonly HrAccess $access,
        private readonly HrScopes $scopes,
        private readonly AuditLogger $audit,
    ) {}

    /** @return Collection<int, HrDocumentKind> Every kind, active or not, everywhere first, then by country and order. */
    public function all(): Collection
    {
        return $this->all ??= HrDocumentKind::query()
            ->orderByRaw('case when country is null then 0 else 1 end')
            ->orderBy('country')
            ->orderBy('sort_order')
            ->orderBy('label')
            ->get();
    }

    /**
     * The label of each kind by its code. A kind for everywhere names a code before a country's kind of the same code.
     *
     * @return array<string, string>
     */
    public function labels(): array
    {
        $labels = [];

        foreach ($this->all() as $kind) {
            $labels[$kind->code] ??= $kind->label;
        }

        return $labels;
    }

    public function label(DocumentKind|string $kind): string
    {
        $code = $kind instanceof DocumentKind ? $kind->value : $kind;

        return $this->labels()[$code] ?? DocumentKind::tryFrom($code)?->label() ?? $code;
    }

    /**
     * The active kinds that apply in a country: those for everywhere and the country's own.
     *
     * @return Collection<int, HrDocumentKind>
     */
    public function forCountry(?string $country): Collection
    {
        $country = $country === null ? null : strtoupper($country);

        return $this->all()
            ->filter(fn (HrDocumentKind $kind): bool => $kind->is_active && ($kind->country === null || $kind->country === $country))
            ->values();
    }

    /**
     * The active kinds that apply to a person, by the country of their company.
     *
     * @return Collection<int, HrDocumentKind>
     */
    public function forPerson(User $person): Collection
    {
        $companyId = $person->employeeProfile?->company_id;

        return $this->forCountry($companyId === null ? null : HrCompany::query()->whereKey($companyId)->value('country'));
    }

    /**
     * The kinds of a list a document can be saved as today: those the DocumentKind enum knows.
     *
     * @param  Collection<int, HrDocumentKind>  $kinds
     * @return Collection<int, HrDocumentKind>
     */
    public function storable(Collection $kinds): Collection
    {
        return $kinds->filter(fn (HrDocumentKind $kind): bool => DocumentKind::tryFrom($kind->code) !== null)->values();
    }

    /** How many days before expiry a kind is flagged; the widest warning when the kind is not set up. */
    public function alertDays(string $code, ?string $country = null): int
    {
        $kind = $this->forCountry($country)->first(fn (HrDocumentKind $kind): bool => $kind->code === $code && $kind->country !== null)
            ?? $this->all()->first(fn (HrDocumentKind $kind): bool => $kind->code === $code && $kind->country === null);

        return $kind?->alert_days ?? 60;
    }

    /** Whether the person may add and change kinds for everywhere (null) or for a country. */
    public function canManage(User $actor, ?string $country): bool
    {
        if ($this->access->managesGroup($actor)) {
            return true;
        }

        if ($country === null) {
            return false;
        }

        $inCountry = HrCompany::query()->where('country', strtoupper($country))->pluck('id');
        $scope = $this->scopes->managed($actor);

        return $inCountry->isNotEmpty() && $inCountry->every(fn (int $id): bool => $scope->coversCompany($id));
    }

    /**
     * The countries the person may keep kinds for: every country with a company for group HR, otherwise the
     * countries all of whose companies they look after.
     *
     * @return list<string>
     */
    public function countriesFor(User $actor): array
    {
        return HrCompany::query()->distinct()->orderBy('country')->pluck('country')
            ->filter(fn (string $country): bool => $this->canManage($actor, $country))
            ->values()
            ->all();
    }

    /**
     * @param  array{label: string, country?: string|null, alert_days: int|string, is_mandatory?: bool|string|null}  $input
     *
     * @throws AuthorizationException when the person does not look after the country, or the whole group
     * @throws LeaveDenied when the kind is already there
     */
    public function add(array $input, User $actor): HrDocumentKind
    {
        $country = ($input['country'] ?? null) ? strtoupper((string) $input['country']) : null;
        $this->authorize($actor, $country);
        $code = Str::slug($input['label'], '_');

        if ($code === '' || HrDocumentKind::query()->where('code', $code)->where('country', $country)->exists()) {
            throw new LeaveDenied('There is already a kind of document called '.$input['label'].($country === null ? '' : ' in '.$country).'.');
        }

        $kind = HrDocumentKind::query()->create([
            'code' => $code,
            'label' => trim($input['label']),
            'country' => $country,
            'alert_days' => (int) $input['alert_days'],
            'is_mandatory' => (bool) ($input['is_mandatory'] ?? false),
            'sort_order' => (int) HrDocumentKind::query()->max('sort_order') + 1,
        ]);

        $this->audit->record('hr_document_kind_added', $actor, 'hr_document_kind', $kind->id, null, $kind->only(['code', 'label', 'country', 'alert_days', 'is_mandatory']));
        $this->all = null;

        return $kind;
    }

    /**
     * @param  array{label: string, alert_days: int|string, is_mandatory?: bool|string|null, is_active?: bool|string|null}  $input
     *
     * @throws AuthorizationException when the person does not look after the kind's country, or the whole group
     */
    public function update(HrDocumentKind $kind, array $input, User $actor): HrDocumentKind
    {
        $this->authorize($actor, $kind->country);
        $before = $kind->only(['label', 'alert_days', 'is_mandatory', 'is_active']);

        $kind->update([
            'label' => trim($input['label']),
            'alert_days' => (int) $input['alert_days'],
            'is_mandatory' => (bool) ($input['is_mandatory'] ?? false),
            'is_active' => (bool) ($input['is_active'] ?? false),
        ]);

        $this->audit->record('hr_document_kind_changed', $actor, 'hr_document_kind', $kind->id, $before, $kind->only(array_keys($before)));
        $this->all = null;

        return $kind;
    }

    /** @throws AuthorizationException */
    private function authorize(User $actor, ?string $country): void
    {
        $this->canManage($actor, $country) || throw new AuthorizationException($country === null
            ? 'Only HR for the whole group can change the kinds of document used everywhere.'
            : 'Only HR for the whole of '.$country.' can change its kinds of document.');
    }
}
