<?php

namespace App\Hr;

use App\Models\User;
use App\Settings\SettingsStore;

/**
 * The optional sections of HR Centre that HR for the whole group may turn off when the company does not use them. A
 * section that is off leaves the sidebar, and its pages send people back to HR Centre. Nothing already recorded in
 * it is removed: turning it on again brings everything back.
 */
final class HrSections
{
    public const SETTING = 'hr_sections_off';

    /** @var array<string, array{label: string, about: string, routes: list<string>}> */
    public const SECTIONS = [
        'comp_off' => ['label' => 'Comp off', 'about' => 'Credit for working on a weekend day or a public holiday, taken later as comp-off leave.', 'routes' => ['hr.comp-off.']],
        'attendance' => ['label' => 'Attendance', 'about' => 'Clock-in times, lateness and overtime from the scanners.', 'routes' => ['hr.attendance.']],
        'travel' => ['label' => 'Travel & expenses', 'about' => 'Business trips, per diems and expense claims.', 'routes' => ['hr.travel.']],
        'performance' => ['label' => 'Performance', 'about' => 'Goals, KPIs and appraisals.', 'routes' => ['hr.performance.']],
        'learning' => ['label' => 'Learning', 'about' => 'Courses and who has finished them.', 'routes' => ['hr.learning.']],
        'surveys' => ['label' => 'Surveys', 'about' => 'Staff surveys and their results.', 'routes' => ['hr.surveys.']],
        'recognition' => ['label' => 'Recognition', 'about' => 'Thank-you notes and awards between colleagues.', 'routes' => ['hr.recognition.']],
        'hiring' => ['label' => 'Hiring', 'about' => 'Requisitions, candidates, interviews and offers.', 'routes' => ['hr.hiring.']],
        'rewards' => ['label' => 'Rewards', 'about' => 'Pay reviews, bonuses and benefits.', 'routes' => ['hr.rewards.']],
        'world' => ['label' => 'World map', 'about' => 'The group on a globe: where people are based, and who is on leave or travelling today.', 'routes' => ['hr.world.']],
        'payroll' => ['label' => 'Payroll', 'about' => 'Monthly pay runs and payslips.', 'routes' => ['hr.payroll.']],
    ];

    /** @var list<string>|null */
    private ?array $off = null;

    public function __construct(
        private readonly SettingsStore $settings,
        private readonly HrAccess $access,
    ) {}

    public function isOn(string $section): bool
    {
        return ! in_array($section, $this->off(), true);
    }

    /** The section a route belongs to, or null for the parts of HR Centre that are always on. */
    public static function sectionOfRoute(?string $routeName): ?string
    {
        foreach (self::SECTIONS as $key => $section) {
            foreach ($section['routes'] as $prefix) {
                if ($routeName !== null && str_starts_with($routeName, $prefix)) {
                    return $key;
                }
            }
        }

        return null;
    }

    /** Whether the route's section, if it has one, is on. */
    public function routeIsOn(?string $routeName): bool
    {
        $section = self::sectionOfRoute($routeName);

        return $section === null || $this->isOn($section);
    }

    /** @return list<string> */
    public function off(): array
    {
        return $this->off ??= array_values(array_intersect(array_keys(self::SECTIONS), (array) $this->settings->get(self::SETTING, [])));
    }

    /** HR for the whole group and administrators decide which sections are in use. */
    public function canChange(User $actor): bool
    {
        return $this->access->managesGroup($actor);
    }

    /**
     * @param  list<string>  $on  The sections to keep on; every other one is turned off.
     */
    public function save(array $on, User $actor): void
    {
        abort_unless($this->canChange($actor), 403);
        $off = array_values(array_diff(array_keys(self::SECTIONS), $on));
        $this->settings->set(self::SETTING, $off, $actor);
        $this->off = $off;
    }
}
