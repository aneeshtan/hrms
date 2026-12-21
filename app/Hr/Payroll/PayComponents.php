<?php

namespace App\Hr\Payroll;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Models\HrCompany;
use App\Models\HrPayComponent;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The pay components of each company and its payroll settings: whether its payroll is worked out here (gross to net,
 * payslips and bank files) or by an outside provider, and its Wage Protection System ids. A company is given a
 * sensible default set the first time its components are asked for. The four parts of pay on the staff file, overtime,
 * unpaid leave and loan repayment are the engine's own: they can be renamed but not removed or switched off, except
 * overtime. Only HR who does HR for the company and sees its pay keeps them.
 */
final class PayComponents
{
    /**
     * The default set: code, name, kind, method, rate, recurrence, WPS part, system key, order, active.
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string, 4: float|null, 5: string, 6: string, 7: string|null, 8: int, 9: bool}>
     */
    public const DEFAULTS = [
        ['BASIC', 'Basic salary', HrPayComponent::EARNING, HrPayComponent::FIXED, null, HrPayComponent::RECURRING, HrPayComponent::WPS_FIXED, 'basic', 10, true],
        ['HOUSING', 'Housing allowance', HrPayComponent::EARNING, HrPayComponent::FIXED, null, HrPayComponent::RECURRING, HrPayComponent::WPS_FIXED, 'housing', 20, true],
        ['TRANSPORT', 'Transport allowance', HrPayComponent::EARNING, HrPayComponent::FIXED, null, HrPayComponent::RECURRING, HrPayComponent::WPS_FIXED, 'transport', 30, true],
        ['OTHER', 'Other allowance', HrPayComponent::EARNING, HrPayComponent::FIXED, null, HrPayComponent::RECURRING, HrPayComponent::WPS_FIXED, 'other', 40, true],
        ['OVERTIME', 'Overtime', HrPayComponent::EARNING, HrPayComponent::HOURLY, 1.25, HrPayComponent::RECURRING, HrPayComponent::WPS_VARIABLE, HrPayComponent::SYSTEM_OVERTIME, 60, true],
        ['BONUS', 'Bonus', HrPayComponent::EARNING, HrPayComponent::FIXED, null, HrPayComponent::ONE_OFF, HrPayComponent::WPS_VARIABLE, null, 70, true],
        ['ARREARS', 'Arrears', HrPayComponent::EARNING, HrPayComponent::FIXED, null, HrPayComponent::ONE_OFF, HrPayComponent::WPS_VARIABLE, null, 75, true],
        ['CORRECTION', 'Correction', HrPayComponent::EARNING, HrPayComponent::FIXED, null, HrPayComponent::ONE_OFF, HrPayComponent::WPS_VARIABLE, null, 80, true],
        ['UNPAID', 'Unpaid leave', HrPayComponent::DEDUCTION, HrPayComponent::FIXED, null, HrPayComponent::RECURRING, HrPayComponent::WPS_FIXED, HrPayComponent::SYSTEM_UNPAID, 110, true],
        ['LOAN', 'Loan repayment', HrPayComponent::DEDUCTION, HrPayComponent::FIXED, null, HrPayComponent::RECURRING, HrPayComponent::WPS_FIXED, HrPayComponent::SYSTEM_LOAN, 120, true],
        ['EE_PENSION', 'Employee pension', HrPayComponent::DEDUCTION, HrPayComponent::PERCENT_OF_BASIC, 0.0, HrPayComponent::RECURRING, HrPayComponent::WPS_FIXED, null, 130, false],
        ['ER_PENSION', 'Employer pension', HrPayComponent::EMPLOYER, HrPayComponent::PERCENT_OF_BASIC, 0.0, HrPayComponent::RECURRING, HrPayComponent::WPS_FIXED, null, 210, false],
    ];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PayAccess $payAccess,
    ) {}

    /**
     * The company's components in order, the default set first given to a company that has none.
     *
     * @return Collection<int, HrPayComponent>
     */
    public function forCompany(HrCompany|int $company): Collection
    {
        $companyId = $company instanceof HrCompany ? $company->id : $company;

        if (! HrPayComponent::query()->where('company_id', $companyId)->exists()) {
            DB::transaction(function () use ($companyId): void {
                foreach (self::DEFAULTS as [$code, $name, $kind, $method, $rate, $recurrence, $wps, $system, $order, $active]) {
                    HrPayComponent::query()->firstOrCreate(['company_id' => $companyId, 'code' => $code], [
                        'name' => $name, 'kind' => $kind, 'method' => $method, 'rate' => $rate, 'recurrence' => $recurrence,
                        'wps_part' => $wps, 'system_key' => $system, 'sort_order' => $order, 'is_active' => $active,
                    ]);
                }
            });
        }

        return HrPayComponent::query()->where('company_id', $companyId)->orderBy('sort_order')->orderBy('name')->get();
    }

    /**
     * Adds a component to a company, or changes one.
     *
     * @param  array{code?: string|null, name: string, kind?: string|null, method?: string|null, rate?: float|int|string|null, recurrence?: string|null, wps_part: string, sort_order?: int|string|null, is_active?: bool|int|string|null}  $input
     */
    public function save(HrCompany $company, ?HrPayComponent $component, array $input, User $actor): HrPayComponent
    {
        $this->authorize($company, $actor);

        if ($component !== null && $component->company_id !== $company->id) {
            throw new LeaveDenied('That component belongs to another company.');
        }

        $this->forCompany($company);
        $created = $component === null;
        $component ??= new HrPayComponent(['company_id' => $company->id]);

        if ($created) {
            $code = strtoupper(trim((string) ($input['code'] ?? '')));

            if (preg_match('/\A[A-Z][A-Z0-9_]{1,19}\z/', $code) !== 1) {
                throw new LeaveDenied('A code is 2 to 20 capital letters, digits or underscores, starting with a letter.');
            }

            if (HrPayComponent::query()->where('company_id', $company->id)->where('code', $code)->exists()) {
                throw new LeaveDenied('The company already has a component with the code '.$code.'.');
            }

            $component->code = $code;
        }

        $component->name = mb_substr(trim($input['name']), 0, 80);
        $component->wps_part = $input['wps_part'];

        if ($component->system_key === null) {
            $component->kind = (string) $input['kind'];
            $component->method = (string) $input['method'];
            $component->recurrence = (string) $input['recurrence'];

            if ($component->method === HrPayComponent::HOURLY) {
                throw new LeaveDenied('Hourly pay is worked out only for overtime.');
            }

            if ($component->recurrence === HrPayComponent::ONE_OFF && $component->method !== HrPayComponent::FIXED) {
                throw new LeaveDenied('A one-off component is a fixed amount entered on the run.');
            }
        }

        if (in_array($component->method, [HrPayComponent::PERCENT_OF_BASIC, HrPayComponent::PERCENT_OF_GROSS, HrPayComponent::HOURLY], true)) {
            $rate = (float) ($input['rate'] ?? 0);

            if ($rate < 0 || $rate > ($component->method === HrPayComponent::HOURLY ? 5 : 100)) {
                throw new LeaveDenied($component->method === HrPayComponent::HOURLY ? 'The overtime rate is between 0 and 5 times the hourly basic.' : 'A percentage is between 0 and 100.');
            }

            $component->rate = number_format($rate, 4, '.', '');
        } else {
            $component->rate = null;
        }

        $keepsOn = $component->system_key !== null && $component->system_key !== HrPayComponent::SYSTEM_OVERTIME;
        $component->is_active = $keepsOn || (bool) ($input['is_active'] ?? false);
        $component->sort_order = (int) ($input['sort_order'] ?? ($component->sort_order ?: 90));
        $component->save();

        $this->audit->record($created ? 'hr_pay_component_added' : 'hr_pay_component_changed', $actor, 'hr_company', $company->id, null, [
            'component_id' => $component->id, 'code' => $component->code, 'kind' => $component->kind, 'method' => $component->method,
            'rate' => $component->rate, 'recurrence' => $component->recurrence, 'wps_part' => $component->wps_part, 'is_active' => $component->is_active,
        ]);

        return $component;
    }

    /**
     * Saves the company's payroll settings.
     *
     * @param  array{payroll_engine?: bool|int|string|null, wps_employer_id?: string|null, wps_bank_code?: string|null}  $input
     */
    public function saveSettings(HrCompany $company, array $input, User $actor): HrCompany
    {
        $this->authorize($company, $actor);

        $employerId = preg_replace('/\D/', '', (string) ($input['wps_employer_id'] ?? ''));
        $bankCode = preg_replace('/\D/', '', (string) ($input['wps_bank_code'] ?? ''));

        if ($employerId !== '' && strlen($employerId) !== 13) {
            throw new LeaveDenied('The employer id of the Ministry of Human Resources is 13 digits.');
        }

        if ($bankCode !== '' && strlen($bankCode) !== 9) {
            throw new LeaveDenied('A bank routing code is 9 digits.');
        }

        $before = ['payroll_engine' => $company->payroll_engine, 'wps_employer_id' => $company->wps_employer_id, 'wps_bank_code' => $company->wps_bank_code];
        $company->forceFill([
            'payroll_engine' => (bool) ($input['payroll_engine'] ?? false),
            'wps_employer_id' => $employerId === '' ? null : $employerId,
            'wps_bank_code' => $bankCode === '' ? null : $bankCode,
        ])->save();

        if ($company->payroll_engine) {
            $this->forCompany($company);
        }

        $this->audit->record('hr_payroll_settings_saved', $actor, 'hr_company', $company->id, $before, [
            'payroll_engine' => $company->payroll_engine, 'wps_employer_id' => $company->wps_employer_id, 'wps_bank_code' => $company->wps_bank_code,
        ]);

        return $company;
    }

    /**
     * Refuses unless the person holds Manage HR, does HR for the company and sees its pay.
     *
     * @throws AuthorizationException
     */
    public function authorize(HrCompany $company, User $actor): void
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->payAccess->authorizeCompany($actor, $company);
    }
}
