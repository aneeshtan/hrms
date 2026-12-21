<?php

namespace App\Hr;

use App\Hr\Hiring\HiringAccess;
use App\Models\HrLink;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * The pages of the People area, in the order their links are shown above each of them, grouped under GROUPS. A page marked `hr` is listed
 * only for people who hold Manage HR; the others are open to everyone on staff. A page also marked `team` is listed,
 * for people without Manage HR, only when someone reports to them, or, when also marked `hiring`, when they sit on an
 * interview panel or hire for a requisition. A page marked `viewer` is also listed for people who read others' HR
 * records through a viewer grant without doing HR work (a country or general manager): the read-only pages. A `quiet`
 * page is linked within the area but left out of the sidebar for people without Manage HR or a team: it is rarely
 * needed and should not stand beside the everyday ones.
 * A page marked `whole` is listed only for HR of the whole group and administrators. A page
 * marked `linked` is listed only on a head office with at least one subsidiary linked (App\Hr\Links).
 */
class HrPages
{
    /** The headings the links are grouped under, in order. */
    public const GROUPS = [
        'me' => 'My HR',
        'together' => 'Growth & culture',
        'team' => 'Team and hiring',
        'desk' => 'HR desk',
    ];

    /** @var list<array{route: string, label: string, group: string, hr: bool, team?: bool, hiring?: bool, viewer?: bool, quiet?: bool, whole?: bool, linked?: bool}> */
    public const PAGES = [
        ['route' => 'hr.index', 'label' => 'HR Centre', 'group' => 'me', 'hr' => false],
        ['route' => 'hr.attendance.index', 'label' => 'Attendance', 'group' => 'me', 'hr' => false, 'viewer' => true],
        ['route' => 'hr.travel.index', 'label' => 'Travel & expenses', 'group' => 'me', 'hr' => false],
        ['route' => 'hr.requests.index', 'label' => 'HR requests', 'group' => 'me', 'hr' => false],
        ['route' => 'hr.policies.index', 'label' => 'Policies', 'group' => 'me', 'hr' => false],
        ['route' => 'hr.people.file', 'label' => 'My file', 'group' => 'me', 'hr' => false],
        ['route' => 'hr.guide.index', 'label' => 'Guide', 'group' => 'me', 'hr' => false],
        ['route' => 'hr.performance.index', 'label' => 'Performance', 'group' => 'together', 'hr' => false],
        ['route' => 'hr.learning.index', 'label' => 'Learning', 'group' => 'together', 'hr' => false],
        ['route' => 'hr.surveys.index', 'label' => 'Surveys', 'group' => 'together', 'hr' => false],
        ['route' => 'hr.recognition.index', 'label' => 'Recognition', 'group' => 'together', 'hr' => false],
        ['route' => 'hr.office.index', 'label' => 'Live office', 'group' => 'team', 'hr' => false],
        ['route' => 'hr.org-chart.index', 'label' => 'Org chart', 'group' => 'team', 'hr' => false],
        ['route' => 'hr.calendar.index', 'label' => 'Team calendar', 'group' => 'team', 'hr' => false, 'team' => true, 'viewer' => true],
        ['route' => 'hr.reports.index', 'label' => 'Reports', 'group' => 'team', 'hr' => false, 'team' => true, 'viewer' => true],
        ['route' => 'hr.hiring.index', 'label' => 'Hiring', 'group' => 'team', 'hr' => false, 'team' => true, 'hiring' => true],
        ['route' => 'hr.people.index', 'label' => 'People directory', 'group' => 'desk', 'hr' => true, 'viewer' => true],
        ['route' => 'hr.world.index', 'label' => 'World map', 'group' => 'desk', 'hr' => true, 'whole' => true],
        ['route' => 'hr.group.index', 'label' => 'Group', 'group' => 'desk', 'hr' => true, 'whole' => true, 'linked' => true],
        ['route' => 'hr.setup.index', 'label' => 'Setup guide', 'group' => 'desk', 'hr' => true],
        ['route' => 'hr.organisation.index', 'label' => 'Organisation', 'group' => 'desk', 'hr' => true],
        ['route' => 'hr.movements.index', 'label' => 'Movements', 'group' => 'desk', 'hr' => true],
        ['route' => 'hr.leave-rules.index', 'label' => 'Leave rules', 'group' => 'desk', 'hr' => true],
        ['route' => 'hr.rewards.index', 'label' => 'Rewards', 'group' => 'desk', 'hr' => true],
        ['route' => 'hr.payroll.index', 'label' => 'Payroll', 'group' => 'desk', 'hr' => true],
    ];

    /** @var array<int, bool> */
    private array $withTeam = [];

    private ?bool $subsidiaries = null;

    public function __construct(private readonly HrAccess $access) {}

    /**
     * @return list<array{route: string, label: string, group: string, hr: bool}>
     */
    public function for(User $user): array
    {
        $manages = $this->access->manages($user);
        $reads = ! $manages && $this->access->isViewer($user);

        $sections = app(HrSections::class);

        return array_values(array_filter(
            self::PAGES,
            fn (array $page): bool => Route::has($page['route'])
                && $sections->routeIsOn($page['route'])
                && (! ($page['whole'] ?? false) || $this->access->managesGroup($user))
                && (! ($page['linked'] ?? false) || $this->hasSubsidiaries())
                && ($manages || ! $page['hr'] || ($reads && ($page['viewer'] ?? false)))
                && ($manages || ! ($page['team'] ?? false) || ($reads && ($page['viewer'] ?? false)) || $this->hasTeam($user) || (($page['hiring'] ?? false) && app(HiringAccess::class)->canOpen($user))),
        ));
    }

    /**
     * The pages of the sidebar.
     *
     * @return list<array{route: string, label: string, group: string, hr: bool}>
     */
    public function forSidebar(User $user): array
    {
        return array_values(array_filter(
            $this->for($user),
            fn (array $page): bool => ! ($page['quiet'] ?? false) || $this->access->manages($user) || $this->hasTeam($user),
        ));
    }

    /** The page's address; My file is the person's own. */
    public static function url(array $page, User $user): string
    {
        return $page['route'] === 'hr.people.file' ? route($page['route'], $user) : route($page['route']);
    }

    /** Whether the page is the one on screen: itself or a page under it. Someone else's file is not My file. */
    public static function isHere(array $page, User $user): bool
    {
        if ($page['route'] === 'hr.people.index') {
            return request()->routeIs('hr.people.index');
        }

        if ($page['route'] === 'hr.people.file') {
            $member = request()->route('member');

            return request()->routeIs($page['route']) && (int) ($member instanceof User ? $member->id : $member) === $user->id;
        }

        // Resignation & exit is a tab of HR requests, and its pages belong under it.
        if ($page['route'] === 'hr.requests.index' && request()->routeIs('hr.exits.*')) {
            return true;
        }

        $section = Str::beforeLast($page['route'], '.index');

        return request()->routeIs($page['route']) || ($section !== 'hr' && request()->routeIs($section.'.*'));
    }

    /**
     * The pages this person may open, grouped under their headings; a group with no page for them is left out.
     *
     * @return array<string, array{label: string, pages: list<array{route: string, label: string, group: string, hr: bool}>}>
     */
    public function groupedFor(User $user): array
    {
        $grouped = [];

        foreach ($this->for($user) as $page) {
            $grouped[$page['group']] ??= ['label' => self::GROUPS[$page['group']], 'pages' => []];
            $grouped[$page['group']]['pages'][] = $page;
        }

        return array_replace(array_intersect_key(self::GROUPS, $grouped), $grouped);
    }

    /** Whether this install is a head office with a subsidiary linked, or with data kept from one. Looked up once. */
    private function hasSubsidiaries(): bool
    {
        return $this->subsidiaries ??= HrLink::query()->where('side', HrLink::HEAD_OFFICE)
            ->where(fn ($links) => $links->where('status', '!=', HrLink::ENDED)->orWhere('data_kept', true))->exists();
    }

    /** Whether anyone with an active account reports to this person. Looked up once per person and request. */
    private function hasTeam(User $user): bool
    {
        return $this->withTeam[$user->id] ??= User::query()->where('reports_to_id', $user->id)->where('is_active', true)->exists();
    }
}
