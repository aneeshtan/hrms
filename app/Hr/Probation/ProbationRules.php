<?php

namespace App\Hr\Probation;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Models\HrCompany;
use App\Models\User;
use App\Settings\SettingsStore;
use Illuminate\Support\Facades\Gate;

/**
 * The longest a probation may run in each company, counted from the joining date, so an extension never goes past
 * what the country's law or the company's contracts allow. HR who looks after a company sets it; a branch with no
 * figure of its own takes its company's, and with none set anywhere it is six months, the longest the UAE allows.
 */
final class ProbationRules
{
    public const SETTING = 'hr.probation.max_months';

    public const DEFAULT_MAX_MONTHS = 6;

    public function __construct(
        private readonly SettingsStore $settings,
        private readonly HrAccess $access,
        private readonly AuditLogger $audit,
    ) {}

    /** The longest probation, in months, for a company or branch. */
    public function maxMonths(?int $companyId): int
    {
        $saved = $this->saved();
        $seen = [];

        while ($companyId !== null && ! isset($seen[$companyId])) {
            if (isset($saved[$companyId])) {
                return $saved[$companyId];
            }

            $seen[$companyId] = true;
            $parent = HrCompany::query()->whereKey($companyId)->value('parent_id');
            $companyId = $parent === null ? null : (int) $parent;
        }

        return self::DEFAULT_MAX_MONTHS;
    }

    /** @return array<int, int> The figures set, by company id. */
    public function saved(): array
    {
        $saved = $this->settings->get(self::SETTING, []);

        return is_array($saved) ? collect($saved)->mapWithKeys(fn (mixed $months, mixed $id): array => [(int) $id => (int) $months])->all() : [];
    }

    /** Sets a company's longest probation, or clears it with null so it takes its company's or the default. */
    public function save(HrCompany $company, ?int $months, User $actor): void
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->access->authorizeCompany($actor, $company);

        if ($months !== null && ($months < 1 || $months > 12)) {
            throw new LeaveDenied('Set a probation of 1 to 12 months.');
        }

        $saved = $this->saved();
        $before = $saved[$company->id] ?? null;

        if ($months === null) {
            unset($saved[$company->id]);
        } else {
            $saved[$company->id] = $months;
        }

        $this->settings->set(self::SETTING, $saved, $actor);
        $this->audit->record('hr_probation_max_saved', $actor, 'hr_company', $company->id, ['max_months' => $before], ['max_months' => $months]);
    }
}
