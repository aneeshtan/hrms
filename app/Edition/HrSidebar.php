<?php

namespace App\Edition;

use App\Hr\HrOverview;
use App\Hr\HrPages;
use App\Models\User;

/**
 * The People pages in a sidebar: the pages this person may open (App\Hr\HrPages) under the sidebar section of each
 * group, which of them is the page being shown, and the count of what waits for them on HR Centre. The page shell
 * (components/layouts/hr-shell) draws from it.
 */
final class HrSidebar
{
    /** The sidebar section each HrPages group sits in. */
    public const SECTIONS = [
        'me' => 'My HR',
        'together' => 'Growth & culture',
        'team' => 'People',
        'desk' => 'HR desk',
    ];

    /** The icon of each People page, as the inside of a 24 × 24 stroked SVG. */
    public const ICONS = [
        'hr.index' => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4"/><path d="M8 2v4"/><path d="M3 10h18"/><path d="m9 16 2 2 4-4"/>',
        'hr.attendance.index' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'hr.travel.index' => '<path d="M2 16h20"/><path d="m5 16 3-9h2l1 5 6 1 2 3"/><path d="M8 20h8"/>',
        'hr.requests.index' => '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>',
        'hr.policies.index' => '<path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/><path d="M14 3v6h6"/><path d="M8 13h8M8 17h6"/>',
        'hr.people.file' => '<circle cx="12" cy="8" r="4"/><path d="M4 21v-1a6 6 0 0 1 6-6h4a6 6 0 0 1 6 6v1"/>',
        'hr.guide.index' => '<circle cx="12" cy="12" r="9"/><path d="M9.5 9.5a2.5 2.5 0 1 1 3.5 2.3c-.7.4-1 1-1 1.7"/><path d="M12 17h.01"/>',
        'hr.office.index' => '<rect x="3" y="3" width="18" height="18"/><path d="M3 11h7V3"/><path d="M14 21v-7h7"/><path d="M10 14v3"/>',
        'hr.org-chart.index' => '<rect x="9" y="2" width="6" height="5" rx="1"/><rect x="3" y="17" width="5" height="5" rx="1"/><rect x="9.5" y="17" width="5" height="5" rx="1"/><rect x="16" y="17" width="5" height="5" rx="1"/><path d="M12 7v5M5.5 17v-5h13v5M12 12v5"/>',
        'hr.calendar.index' => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18M8 14h.01M12 14h.01M16 14h.01M8 18h.01M12 18h.01"/>',
        'hr.performance.index' => '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1"/>',
        'hr.learning.index' => '<path d="M22 10 12 5 2 10l10 5 10-5z"/><path d="M6 12v5c3 2 9 2 12 0v-5"/>',
        'hr.surveys.index' => '<rect x="8" y="2" width="8" height="4" rx="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="m9 14 2 2 4-4"/>',
        'hr.recognition.index' => '<path d="m12 2 3.1 6.3 6.9 1-5 4.9 1.2 6.8L12 17.8 5.8 21l1.2-6.8-5-4.9 6.9-1z"/>',
        'hr.reports.index' => '<path d="M3 3v18h18"/><path d="M7 15v2M12 11v6M17 7v10"/>',
        'hr.hiring.index' => '<circle cx="9" cy="8" r="4"/><path d="M2 21v-1a6 6 0 0 1 6-6h2a6 6 0 0 1 6 6v1"/><path d="M19 8v6M16 11h6"/>',
        'hr.exits.index' => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5"/><path d="M21 12H9"/>',
        'hr.world.index' => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18"/><path d="M12 3a14 14 0 0 1 0 18a14 14 0 0 1 0-18z"/>',
        'hr.setup.index' => '<path d="m3 6 1.5 1.5L7 5"/><path d="m3 12.5 1.5 1.5L7 11.5"/><path d="m3 19 1.5 1.5L7 18"/><path d="M11 6h10M11 12.5h10M11 19h10"/>',
        'hr.organisation.index' => '<rect x="9" y="2" width="6" height="5" rx="1"/><rect x="2" y="17" width="6" height="5" rx="1"/><rect x="16" y="17" width="6" height="5" rx="1"/><path d="M12 7v5M5 17v-3h14v3"/>',
        'hr.movements.index' => '<path d="M7 4 3 8l4 4"/><path d="M3 8h14"/><path d="m17 20 4-4-4-4"/><path d="M21 16H7"/>',
        'hr.leave-rules.index' => '<path d="M4 21v-7M4 10V3M12 21v-9M12 8V3M20 21v-5M20 12V3M1 14h6M9 8h6M17 16h6"/>',
        'hr.rewards.index' => '<rect x="3" y="8" width="18" height="4" rx="1"/><path d="M12 8v13"/><path d="M19 12v7a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2v-7"/><path d="M7.5 8a2.5 2.5 0 0 1 0-5C11 3 12 8 12 8s1-5 4.5-5a2.5 2.5 0 0 1 0 5"/>',
        'hr.payroll.index' => '<rect x="2" y="6" width="20" height="12" rx="2"/><circle cx="12" cy="12" r="2"/><path d="M6 12h.01M18 12h.01"/>',
        'hr.accounts.index' => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        'hr.integrations.index' => '<path d="M9 7V3M15 7V3"/><path d="M6 7h12v4a6 6 0 0 1-12 0z"/><path d="M12 17v4"/>',
        'hr.links.index' => '<circle cx="6" cy="6" r="3"/><circle cx="18" cy="6" r="3"/><circle cx="12" cy="19" r="3"/><path d="M8.5 7.5 11 16.5M15.5 7.5 13 16.5"/>',
        'hr.group.index' => '<rect x="3" y="10" width="7" height="11"/><rect x="14" y="3" width="7" height="18"/><path d="M6 14h1M6 17h1M17 7h1M17 11h1M17 15h1"/>',
        'hr.security.index' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/>',
        'hr.branding.edit' => '<circle cx="13.5" cy="6.5" r="1.5"/><circle cx="17.5" cy="10.5" r="1.5"/><circle cx="8.5" cy="7.5" r="1.5"/><circle cx="6.5" cy="12.5" r="1.5"/><path d="M12 2a10 10 0 0 0 0 20 2 2 0 0 0 2-2v-.5a2 2 0 0 1 2-2h1.5A4.5 4.5 0 0 0 22 13 10 10 0 0 0 12 2z"/>',
    ];

    public function __construct(
        private readonly HrOverview $overview,
        private readonly HrPages $pages,
    ) {}

    /**
     * The People pages of this person by sidebar section, the route of the page being shown (HR Centre when none of the
     * others is), and how many things wait for them on HR Centre. Nothing for a machine account.
     *
     * @return array{allowed: bool, waiting: int, sections: array<string, list<array<string, mixed>>>, owner: string}
     */
    public function for(User $user): array
    {
        $allowed = ! ($user->role?->isMachine() ?? false);
        $waiting = $allowed ? $this->overview->waitingCount($user) : 0;
        $pages = $allowed ? $this->pages->forSidebar($user) : [];

        $sections = [];
        foreach (self::SECTIONS as $group => $title) {
            $sections[$title] = array_values(array_filter($pages, fn (array $page): bool => $page['group'] === $group));
        }

        $owner = 'hr.index';
        foreach ($pages as $page) {
            if ($page['route'] !== 'hr.index' && HrPages::isHere($page, $user)) {
                $owner = $page['route'];
            }
        }

        return ['allowed' => $allowed, 'waiting' => $waiting, 'sections' => $sections, 'owner' => $owner];
    }

    /** The full stroked SVG icon of a page, with a dot for a page that has none of its own. */
    public static function icon(string $route): string
    {
        return '<svg class="hrc-nav-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
            .(self::ICONS[$route] ?? '<circle cx="12" cy="12" r="3"/>').'</svg>';
    }
}
