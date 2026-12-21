<?php

namespace App\Hr\Attendance;

use App\Audit\AuditLogger;
use App\Hr\Access\Scope;
use App\Hr\LeaveDenied;
use App\Models\EmployeeProfile;
use App\Models\User;
use App\Settings\SettingsStore;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Office hours and overtime rules for attendance, kept in the settings table under `hr_attendance`. Each company may
 * have its own start, end and grace minutes and its own overtime rule; a company without its own follows the
 * company-wide line. Whether late arrivals are counted at all is one switch for everyone, and so is the order the door
 * scanner writes DD/MM/YYYY-style dates in when a file does not show it (day first unless HR says otherwise).
 *
 * Overtime is paid to the employment types and grades listed (by default labour only); everyone else is shown
 * "comp off instead".
 */
final class AttendanceSettings
{
    public const SETTING = 'hr_attendance';

    /** @var array{start: string, end: string, grace: int, overtime_types: list<string>, overtime_grades: list<string>} */
    public const DEFAULT_HOURS = ['start' => '09:00', 'end' => '18:00', 'grace' => 15, 'overtime_types' => ['labour'], 'overtime_grades' => []];

    /** @var array{count_lateness: bool, scanner_date_order: string, default: array<string, mixed>, companies: array<string, array<string, mixed>>}|null */
    private ?array $saved = null;

    public function __construct(
        private readonly SettingsStore $settings,
        private readonly AuditLogger $audit,
    ) {}

    /** Drops what this instance remembers, so the next question reads the settings again. */
    public function forget(): void
    {
        $this->saved = null;
    }

    public function countsLateness(): bool
    {
        return $this->read()['count_lateness'];
    }

    /** BiostarDailyReport::DAY_FIRST or ::MONTH_FIRST: how to read a file whose dates do not show their order. */
    public function scannerDateOrder(): string
    {
        return $this->read()['scanner_date_order'];
    }

    /**
     * The hours of a company, or the company-wide ones when it has none of its own (or for null).
     *
     * @return array{start: string, end: string, grace: int, overtime_types: list<string>, overtime_grades: list<string>, own: bool}
     */
    public function hoursFor(?int $companyId): array
    {
        $saved = $this->read();
        $own = $companyId !== null && isset($saved['companies'][(string) $companyId]);

        return self::normalise($own ? $saved['companies'][(string) $companyId] : $saved['default']) + ['own' => $own];
    }

    /**
     * The hours that apply to a person, by the company on their file. Needs employeeProfile loaded.
     *
     * @return array{start: string, end: string, grace: int, overtime_types: list<string>, overtime_grades: list<string>, own: bool}
     */
    public function hoursOf(User $person): array
    {
        return $this->hoursFor($person->employeeProfile?->company_id);
    }

    /** Whether a person is paid overtime: their employment type or grade is listed for their company. Needs employeeProfile.grade loaded. */
    public function overtimeEligible(User $person): bool
    {
        $hours = $this->hoursOf($person);
        $type = $person->employeeProfile?->employment_type ?? 'employee';
        $gradeCode = $person->employeeProfile?->grade?->code;

        return in_array($type, $hours['overtime_types'], true)
            || ($gradeCode !== null && in_array(mb_strtoupper($gradeCode), $hours['overtime_grades'], true));
    }

    /**
     * Saves the company-wide line, the companies' own lines, the lateness switch and the scanner date order. A
     * company line left blank follows the company-wide one; a date order left out keeps the saved one.
     *
     * With a scope that is not the whole group (HR of a country or company), only the lines of the companies in it
     * change: the company-wide line, the switch, the date order and every other company's line stay as saved.
     *
     * @param  array<string, array{start?: string|null, end?: string|null, grace?: int|string|null, overtime_types?: list<string>|null, overtime_grades?: string|null}>  $lines  Keyed "default" or a company id.
     *
     * @throws AuthorizationException when a scoped actor sends a line for a company outside their scope
     */
    public function save(array $lines, bool $countLateness, User $actor, ?string $scannerDateOrder = null, ?Scope $scope = null): void
    {
        $before = $this->read();
        $limited = $scope !== null && ! $scope->isAll();
        $companies = $limited
            ? array_filter($before['companies'], fn (mixed $line, int|string $id): bool => ! $scope->coversCompany((int) $id), ARRAY_FILTER_USE_BOTH)
            : [];

        foreach ($lines as $key => $line) {
            $blank = trim((string) ($line['start'] ?? '')) === '' && trim((string) ($line['end'] ?? '')) === '';

            if ($limited && $key === 'default') {
                continue;
            }

            if ($limited && ! $scope->coversCompany((int) $key)) {
                throw new AuthorizationException('That company is outside the people you look after.');
            }

            if ($key !== 'default' && $blank) {
                continue;
            }

            $clean = self::clean($line);

            if ($key === 'default') {
                $default = $clean;
            } else {
                $companies[(string) (int) $key] = $clean;
            }
        }

        $dateOrder = ! $limited && array_key_exists((string) $scannerDateOrder, BiostarDailyReport::DATE_ORDERS) ? (string) $scannerDateOrder : $before['scanner_date_order'];
        $countLateness = $limited ? $before['count_lateness'] : $countLateness;
        $value = ['count_lateness' => $countLateness, 'scanner_date_order' => $dateOrder, 'default' => $default ?? $before['default'], 'companies' => $companies];
        $this->settings->set(self::SETTING, $value, $actor);
        $this->saved = null;
        $this->audit->record('hr_attendance_settings_saved', $actor, 'setting', self::SETTING, $before, $value);
    }

    /** @return array{count_lateness: bool, scanner_date_order: string, default: array<string, mixed>, companies: array<string, array<string, mixed>>} */
    private function read(): array
    {
        if ($this->saved === null) {
            $saved = (array) $this->settings->get(self::SETTING, []);
            $this->saved = [
                'count_lateness' => (bool) ($saved['count_lateness'] ?? true),
                'scanner_date_order' => ($saved['scanner_date_order'] ?? null) === BiostarDailyReport::MONTH_FIRST ? BiostarDailyReport::MONTH_FIRST : BiostarDailyReport::DAY_FIRST,
                'default' => (array) ($saved['default'] ?? self::DEFAULT_HOURS),
                'companies' => (array) ($saved['companies'] ?? []),
            ];
        }

        return $this->saved;
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array{start: string, end: string, grace: int, overtime_types: list<string>, overtime_grades: list<string>}
     */
    private static function clean(array $line): array
    {
        $start = trim((string) ($line['start'] ?? ''));
        $end = trim((string) ($line['end'] ?? ''));

        foreach ([$start, $end] as $time) {
            if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
                throw new LeaveDenied('Write office hours as HH:MM, for example 09:00 and 18:00.');
            }
        }

        if ($end <= $start) {
            throw new LeaveDenied('The office closes after it opens: choose an end time after the start time.');
        }

        $grace = (int) ($line['grace'] ?? 0);

        if ($grace < 0 || $grace > 180) {
            throw new LeaveDenied('Grace is between 0 and 180 minutes.');
        }

        $types = array_values(array_intersect(array_keys(EmployeeProfile::EMPLOYMENT_TYPES), (array) ($line['overtime_types'] ?? [])));
        $grades = array_values(array_unique(array_filter(array_map(
            fn (string $grade): string => mb_strtoupper(mb_substr(trim($grade), 0, 20)),
            explode(',', (string) ($line['overtime_grades'] ?? '')),
        ))));

        return ['start' => $start, 'end' => $end, 'grace' => $grace, 'overtime_types' => $types, 'overtime_grades' => $grades];
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array{start: string, end: string, grace: int, overtime_types: list<string>, overtime_grades: list<string>}
     */
    private static function normalise(array $line): array
    {
        return [
            'start' => (string) ($line['start'] ?? self::DEFAULT_HOURS['start']),
            'end' => (string) ($line['end'] ?? self::DEFAULT_HOURS['end']),
            'grace' => (int) ($line['grace'] ?? self::DEFAULT_HOURS['grace']),
            'overtime_types' => array_values((array) ($line['overtime_types'] ?? self::DEFAULT_HOURS['overtime_types'])),
            'overtime_grades' => array_values((array) ($line['overtime_grades'] ?? [])),
        ];
    }
}
