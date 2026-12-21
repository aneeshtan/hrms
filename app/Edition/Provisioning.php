<?php

namespace App\Edition;

use App\Audit\AuditLogger;
use App\Auth\Role;
use App\Auth\SetupLinks;
use App\Branding\Branding;
use App\Branding\BrandSettings;
use App\Hr\Access\HrScopes;
use App\Hr\Checklists;
use App\Hr\Helpdesk\RequestCategories;
use App\Hr\LeaveType;
use App\Hr\Org\Organisation;
use App\Models\HrCompany;
use App\Models\HrDocumentKind;
use App\Models\HrGrade;
use App\Models\HrHoliday;
use App\Models\User;
use App\Team\Departments;
use Illuminate\Support\Facades\DB;

/**
 * Sets up a new HR-edition install from the client's answers, the same way each time: the first administrator, the
 * brand, the first company of the group (its country, currency, time zone and working week) and the standard grades.
 * Run again with the same answers it finds everything there and changes nothing.
 *
 * It only adds: nothing is ever deleted, and a company or account that is already there is kept as it is. It refuses
 * a database where other people are already on staff unless the operator says so, and an email that already belongs
 * to someone who is not an active administrator.
 *
 * The administrator gets no password. Their account waits for the one-time setup link (SetupLinks), which sets a
 * password and an authenticator; the link is handed back to be printed on the console, never stored or mailed.
 *
 * The other standard data the setup guide expects comes with the install itself and is only reported: the document
 * kinds and the UAE public holidays (migrations), the kinds of leave (LeaveType), and the checklists and request
 * categories (their services' defaults until HR saves its own). Saving those defaults here would tick the guide's
 * steps that ask HR to read and confirm them.
 *
 * @phpstan-type Step array{key: string, label: string, state: string, detail: string}
 */
final class Provisioning
{
    public const CREATE = 'create';

    public const CHANGE = 'change';

    public const KEEP = 'keep';

    public function __construct(
        private readonly SetupLinks $setupLinks,
        private readonly Organisation $organisation,
        private readonly BrandSettings $brandSettings,
        private readonly Branding $brand,
        private readonly Checklists $checklists,
        private readonly RequestCategories $requestCategories,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * How many active people other than the named administrator are already on staff.
     */
    public function othersOnStaff(ProvisionAnswers $answers): int
    {
        return Departments::staff(User::query())->where('email', '!=', $answers->get('admin.email'))->count();
    }

    /**
     * What would be done, step by step, without writing anything.
     *
     * @return list<Step>
     *
     * @throws ProvisionRefused
     */
    public function plan(ProvisionAnswers $answers, bool $forceExisting = false): array
    {
        $this->refuseWhenUnsafe($answers, $forceExisting);

        return $this->steps($answers);
    }

    /**
     * Does it: every change in one transaction, so a failure leaves the database as it was.
     *
     * @return array{steps: list<Step>, setup_url: string|null}
     *
     * @throws ProvisionRefused
     */
    public function apply(ProvisionAnswers $answers, bool $forceExisting = false): array
    {
        $this->refuseWhenUnsafe($answers, $forceExisting);
        $steps = $this->steps($answers);

        if (collect($steps)->every(fn (array $step): bool => $step['state'] === self::KEEP)) {
            return ['steps' => $steps, 'setup_url' => null];
        }

        $setupUrl = DB::transaction(function () use ($answers, $steps): ?string {
            $byKey = collect($steps)->keyBy('key');
            $admin = $this->administrator($answers);
            $created = $admin === null;

            if ($admin === null) {
                $admin = User::create(['name' => $answers->get('admin.name'), 'email' => $answers->get('admin.email'), 'role' => Role::Administrator, 'is_active' => true]);
                $this->audit->record('user_created', null, 'user', $admin->id, after: ['email' => $admin->email, 'role' => Role::Administrator->value], context: ['source' => 'hr:provision']);
                app(HrScopes::class)->forget();
            }

            if ($byKey['brand']['state'] !== self::KEEP) {
                $this->brandSettings->save($this->brandValues($answers), [], [], $admin);
            }

            if ($byKey['company']['state'] === self::CREATE) {
                $this->organisation->saveCompany(null, $answers->company(), $admin);
            }

            if ($byKey['grades']['state'] === self::CREATE) {
                $this->organisation->addStandardGrades($admin);
            }

            $this->audit->record('hr_install_provisioned', null, 'setting', 'install', after: [
                'changed' => collect($steps)->reject(fn (array $step): bool => $step['state'] === self::KEEP)->pluck('key')->values()->all(),
                'company' => $answers->get('company.name'),
                'product_name' => $answers->get('brand.name'),
            ], context: ['source' => 'hr:provision']);

            return $created ? $this->setupLinks->issue($admin) : null;
        });

        return ['steps' => $steps, 'setup_url' => $setupUrl];
    }

    /**
     * @throws ProvisionRefused
     */
    private function refuseWhenUnsafe(ProvisionAnswers $answers, bool $forceExisting): void
    {
        $existing = User::query()->where('email', $answers->get('admin.email'))->first();

        if ($existing !== null && ($existing->role !== Role::Administrator || ! $existing->is_active)) {
            throw new ProvisionRefused($answers->get('admin.email').' already has an account that is not an active administrator. Nothing was changed. Use another email, or change that account on Staff accounts.');
        }

        $others = $this->othersOnStaff($answers);

        if ($others > 0 && ! $forceExisting) {
            throw new ProvisionRefused('This database already has '.$others.' '.($others === 1 ? 'person' : 'people').' on staff, so it is not a new install. Nothing was changed. Run again with --force-existing to add only what is missing; nothing is ever deleted.');
        }
    }

    /** @return list<Step> */
    private function steps(ProvisionAnswers $answers): array
    {
        $admin = $this->administrator($answers);
        $company = HrCompany::query()->whereNull('parent_id')->whereRaw('lower(name) = ?', [mb_strtolower((string) $answers->get('company.name'))])->first();
        $country = (string) $answers->get('company.country');
        $brandChanges = $this->brandChanges($answers);
        $kinds = HrDocumentKind::query()->where('is_active', true)->where(fn ($query) => $query->whereNull('country')->orWhere('country', $country))->count();
        $holidays = HrHoliday::query()->where('country', $country)->whereDate('date', '>=', now()->toDateString())->count();
        $templates = $this->checklists->templates();

        return [
            $admin === null
                ? $this->step('administrator', 'First administrator', self::CREATE, $answers->get('admin.name').' <'.$answers->get('admin.email').'>, with no password: a one-time setup link is printed here.')
                : $this->step('administrator', 'First administrator', self::KEEP, $admin->email.' is already an administrator.'.($admin->hasCompletedSetup() ? '' : ' They have not finished setting up: php artisan hr:user:setup-link '.$admin->email.' prints a new link.')),
            $brandChanges === []
                ? $this->step('brand', 'Brand', self::KEEP, $this->brand->productName().' for '.$this->brand->organisationName().'.')
                : $this->step('brand', 'Brand', $this->brand->saved() === [] ? self::CREATE : self::CHANGE, 'Sets '.implode(', ', $brandChanges).'.'),
            $company === null
                ? $this->step('company', 'First company', self::CREATE, $answers->get('company.name').' in '.$country.', paid in '.$answers->get('company.currency').', '.$answers->get('company.timezone').', '.HrCompany::WORK_PATTERNS[$answers->get('company.working_week')].'. Left as a draft for HR to confirm in the setup guide.')
                : $this->step('company', 'First company', self::KEEP, $company->name.' is already there ('.$company->country.', '.$company->currency.'); kept as it is.'),
            HrGrade::query()->exists()
                ? $this->step('grades', 'Grades', self::KEEP, HrGrade::query()->count().' grades are already there.')
                : $this->step('grades', 'Grades', self::CREATE, 'The standard grades A to K, for HR to correct in the setup guide.'),
            $this->step('leave_types', 'Kinds of leave', self::KEEP, count(LeaveType::cases()).' built-in kinds ('.implode(', ', array_map(fn (LeaveType $type): string => strtolower($type->label()), LeaveType::cases())).').'),
            $this->step('document_kinds', 'Document kinds', self::KEEP, $kinds > 0 ? $kinds.' kinds apply in '.$country.'.' : 'None yet: they come with the migrations; HR can add them in the setup guide.'),
            $this->step('holidays', 'Public holidays', self::KEEP, $holidays > 0 ? $holidays.' upcoming holidays for '.$country.'.' : 'None yet for '.$country.': HR adds them on Leave rules (a setup guide step).'),
            $this->step('checklists', 'Checklists', self::KEEP, count($templates['onboarding']).' joining and '.count($templates['offboarding']).' leaving steps, ready for HR to review.'),
            $this->step('request_categories', 'Request categories', self::KEEP, count($this->requestCategories->all()).' categories.'),
        ];
    }

    private function administrator(ProvisionAnswers $answers): ?User
    {
        return User::query()->where('email', $answers->get('admin.email'))->where('role', Role::Administrator->value)->where('is_active', true)->first();
    }

    /**
     * The names of the brand values the answers would change.
     *
     * @return list<string>
     */
    private function brandChanges(ProvisionAnswers $answers): array
    {
        $saved = $this->brand->saved();
        $current = $saved === [] ? null : $this->brand->formValues();
        $changes = [];

        foreach ($answers->brand() as $key => $value) {
            if ($key === 'colours') {
                foreach ($value as $colour => $hex) {
                    if ($current === null || ($current['colours'][$colour] ?? null) !== $hex) {
                        $changes[] = $colour.' colour';
                    }
                }

                continue;
            }

            if ($current === null || (string) ($current[$key] ?? '') !== $value) {
                $changes[] = str_replace('_', ' ', $key);
            }
        }

        return $changes;
    }

    /**
     * Every value BrandSettings::save expects. On an install with no brand saved yet, anything not answered is left
     * blank rather than taken from config, so no other organisation's address or website shows under the client's name.
     *
     * @return array<string, mixed>
     */
    private function brandValues(ProvisionAnswers $answers): array
    {
        $base = $this->brand->saved() === []
            ? array_fill_keys(array_keys(BrandSettings::TEXT), '') + ['font_family' => 'Asap', 'timezone' => $answers->get('company.timezone'), 'colours' => []]
            : $this->brand->formValues();
        $brand = $answers->brand();
        $colours = array_replace(array_intersect_key((array) ($base['colours'] ?? []), array_flip(BrandSettings::COLOURS)), $brand['colours'] ?? []);
        unset($brand['colours']);

        return array_replace($base, $brand, ['colours' => $colours]);
    }

    /** @return Step */
    private function step(string $key, string $label, string $state, string $detail): array
    {
        return ['key' => $key, 'label' => $label, 'state' => $state, 'detail' => $detail];
    }
}
