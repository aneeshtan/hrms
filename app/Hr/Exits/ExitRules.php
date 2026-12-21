<?php

namespace App\Hr\Exits;

use App\Hr\Org\Organisation;
use App\Models\User;
use App\Settings\SettingsStore;

/**
 * The rules of leaving that differ by country, kept as data HR edits on the Resignation & exit page: how a final
 * settlement is worked out (`hr_settlement_rules`, by country code, with a default), notice periods that local law
 * sets differently from the grade (`hr_notice_months_override`, by company and grade code), and whether an account is
 * disabled by itself after the last working day (`hr_exit_auto_disable`).
 */
final class ExitRules
{
    public const SETTING_RULES = 'hr_settlement_rules';

    public const SETTING_NOTICE = 'hr_notice_months_override';

    public const SETTING_AUTO_DISABLE = 'hr_exit_auto_disable';

    /** The rule set used for a country with none of its own. */
    public const DEFAULT_COUNTRY = 'default';

    public const MAX_TIERS = 4;

    /** What a rule set holds when HR has entered nothing: leave paid on calendar days, no gratuity. */
    public const BLANK = [
        'leave_basis' => 'gross',
        'leave_divisor' => 365,
        'notice_divisor' => 365,
        'gratuity_basis' => 'basic',
        'gratuity_divisor' => 365,
        'gratuity_tiers' => [],
        'gratuity_min_months' => 0,
        'gratuity_cap_months' => null,
        'resignation_reduces' => false,
    ];

    /**
     * The United Arab Emirates as pre-filled: leave paid on 261 working days a year; gratuity of 21 days of basic pay
     * a year for the first five years and 30 after, nothing under a year, capped at two years of basic pay.
     */
    public const UAE = [
        'leave_divisor' => 261,
        'gratuity_tiers' => [['up_to_years' => 5, 'days_per_year' => 21], ['up_to_years' => null, 'days_per_year' => 30]],
        'gratuity_min_months' => 12,
        'gratuity_cap_months' => 24,
    ] + self::BLANK;

    public const BASES = ['basic' => 'Basic pay', 'gross' => 'Gross pay'];

    public function __construct(
        private readonly SettingsStore $settings,
        private readonly Organisation $organisation,
    ) {}

    /**
     * Every rule set by country code, the default first.
     *
     * @return array<string, array<string, mixed>>
     */
    public function all(): array
    {
        $saved = (array) $this->settings->get(self::SETTING_RULES, []);
        $rules = [self::DEFAULT_COUNTRY => self::BLANK, 'AE' => self::UAE];

        foreach ($saved as $country => $rule) {
            $rules[(string) $country] = $this->clean((array) $rule);
        }

        return $rules;
    }

    /**
     * The rule set of a country, or the default when it has none.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    public function for(?string $country): array
    {
        $rules = $this->all();
        $country = strtoupper(trim((string) $country));

        return isset($rules[$country]) ? [$country, $rules[$country]] : [self::DEFAULT_COUNTRY, $rules[self::DEFAULT_COUNTRY]];
    }

    /** @param  array<string, mixed>  $input */
    public function save(string $country, array $input, User $actor): void
    {
        $country = $country === self::DEFAULT_COUNTRY ? $country : strtoupper(trim($country));
        $saved = (array) $this->settings->get(self::SETTING_RULES, []);
        $saved[$country] = $this->clean($input);

        $this->settings->set(self::SETTING_RULES, $saved, $actor);
    }

    /**
     * Notice periods that replace the grade's own, one row per company and grade code.
     *
     * @return list<array{company_id: int, grade: string, months: int}>
     */
    public function noticeOverrides(): array
    {
        $rows = [];

        foreach ((array) $this->settings->get(self::SETTING_NOTICE, []) as $companyId => $grades) {
            foreach ((array) $grades as $grade => $months) {
                $rows[] = ['company_id' => (int) $companyId, 'grade' => (string) $grade, 'months' => (int) $months];
            }
        }

        return $rows;
    }

    /** @param  list<array<string, mixed>>  $rows  Rows with no company or grade are dropped. */
    public function saveNoticeOverrides(array $rows, User $actor): void
    {
        $map = [];

        foreach ($rows as $row) {
            $grade = strtoupper(trim((string) ($row['grade'] ?? '')));

            if (empty($row['company_id']) || $grade === '' || ! is_numeric($row['months'] ?? null)) {
                continue;
            }

            $map[(int) $row['company_id']][$grade] = max(0, min(12, (int) $row['months']));
        }

        $this->settings->set(self::SETTING_NOTICE, $map, $actor);
    }

    /** The notice a person gives, in months: their company's override for their grade, else the grade's own. */
    public function noticeMonths(User $person): int
    {
        $company = $this->organisation->companyOf($person);
        $grade = $this->organisation->gradeOf($person);

        if ($company !== null && $grade !== null) {
            $map = (array) $this->settings->get(self::SETTING_NOTICE, []);
            $months = $map[$company->id][strtoupper($grade->code)] ?? null;

            if ($months !== null) {
                return (int) $months;
            }
        }

        return $this->organisation->noticeMonths($person);
    }

    public function autoDisable(): bool
    {
        return (bool) $this->settings->get(self::SETTING_AUTO_DISABLE, false);
    }

    public function setAutoDisable(bool $on, User $actor): void
    {
        $this->settings->set(self::SETTING_AUTO_DISABLE, $on, $actor);
    }

    /**
     * A rule set with every key present and every figure in range.
     *
     * @param  array<string, mixed>  $rule
     * @return array<string, mixed>
     */
    private function clean(array $rule): array
    {
        $basis = fn (string $key): string => array_key_exists((string) ($rule[$key] ?? ''), self::BASES) ? (string) $rule[$key] : self::BLANK[$key];
        $divisor = fn (string $key): int => max(1, min(366, (int) ($rule[$key] ?? self::BLANK[$key]) ?: self::BLANK[$key]));
        $tiers = [];

        foreach (array_slice(array_values((array) ($rule['gratuity_tiers'] ?? [])), 0, self::MAX_TIERS) as $tier) {
            $days = (float) ($tier['days_per_year'] ?? 0);
            $upTo = ($tier['up_to_years'] ?? '') === '' || $tier['up_to_years'] === null ? null : (float) $tier['up_to_years'];

            if ($days > 0) {
                $tiers[] = ['up_to_years' => $upTo, 'days_per_year' => $days];
            }
        }

        // Tiers run in order of service; the open-ended one comes last.
        usort($tiers, fn (array $a, array $b): int => ($a['up_to_years'] ?? PHP_FLOAT_MAX) <=> ($b['up_to_years'] ?? PHP_FLOAT_MAX));
        $cap = $rule['gratuity_cap_months'] ?? null;

        return [
            'leave_basis' => $basis('leave_basis'),
            'leave_divisor' => $divisor('leave_divisor'),
            'notice_divisor' => $divisor('notice_divisor'),
            'gratuity_basis' => $basis('gratuity_basis'),
            'gratuity_divisor' => $divisor('gratuity_divisor'),
            'gratuity_tiers' => $tiers,
            'gratuity_min_months' => max(0, (int) ($rule['gratuity_min_months'] ?? 0)),
            'gratuity_cap_months' => $cap === null || $cap === '' ? null : max(0, (float) $cap),
            'resignation_reduces' => (bool) ($rule['resignation_reduces'] ?? false),
        ];
    }
}
