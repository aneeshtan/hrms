<?php

namespace App\Hr\Org;

use App\Hr\Access\HrScopes;
use App\Hr\HrAccess;
use App\Models\HrCompany;
use App\Models\User;
use App\Team\Departments;
use Illuminate\Support\Collection;

/**
 * The organisation chart of the People area: reporting lines (users.reports_to_id) as a tree, read one level at a
 * time so a group of thousands opens quickly.
 *
 * What a person sees is their reach. HR and viewers see everyone in their part of the group (their HR or viewer
 * scope), and may narrow it to one company with its branches. Everyone also sees their own line: their managers up
 * to the top, the colleagues who share their manager, and everyone who reports to them however deep, so a manager
 * sees their whole reporting tree. Someone whose manager is outside the reach starts a line of their own at the top.
 *
 * Each person shows their name, job title and company, and how many people report to them directly and in all. For
 * HR and viewers the counts are of the people in their reach; for everyone else they are of the whole staff, since a
 * person sees only part of the lines above them. Nothing about pay is read. Only active staff are shown.
 */
final class OrgChart
{
    /** The most people listed at one level; search finds the rest. */
    public const LEVEL_LIMIT = 300;

    public const SEARCH_LIMIT = 10;

    /** @var array<string, array{people: array<int, array{manager: int|null, company: int|null}>, reach: array<int, true>, wide: bool, children: array<int, list<int>>, counts: array<int, array{direct: int, total: int}>}> */
    private array $built = [];

    public function __construct(
        private readonly HrAccess $access,
        private readonly HrScopes $scopes,
    ) {}

    /**
     * The companies and branches the person may narrow the chart to: those of their HR or viewer scope. Empty for
     * someone who sees only their own line.
     *
     * @return Collection<int, HrCompany>
     */
    public function companiesFor(User $viewer): Collection
    {
        return $this->scopes->companiesFor($viewer, managedOnly: false);
    }

    /** Whether the person sees a part of the group rather than only their own line. */
    public function seesPart(User $viewer): bool
    {
        return ! $this->access->visible($viewer)->isEmpty();
    }

    /**
     * The people one level down: under the given person, or at the top of the chart when none is given.
     *
     * @return array{nodes: list<array{id: int, name: string, title: string|null, company: string|null, direct: int, total: int, opens: bool, file: string|null}>, more: int}
     */
    public function level(User $viewer, ?int $parentId, ?int $companyId = null): array
    {
        $chart = $this->chart($viewer, $companyId);

        if ($parentId !== null && ! isset($chart['reach'][$parentId])) {
            return ['nodes' => [], 'more' => 0];
        }

        $ids = $chart['children'][$parentId ?? 0] ?? [];

        if ($parentId === null) {
            // The top of the chart leads with whoever has the most people below them; names break a tie as elsewhere.
            $order = array_flip($ids);
            usort($ids, fn (int $a, int $b): int => (($chart['counts'][$b]['total'] ?? 0) <=> ($chart['counts'][$a]['total'] ?? 0)) ?: $order[$a] <=> $order[$b]);
        }

        return ['nodes' => $this->nodes($viewer, $chart, array_slice($ids, 0, self::LEVEL_LIMIT)), 'more' => max(0, count($ids) - self::LEVEL_LIMIT)];
    }

    /**
     * People in the reach whose name matches, each with the line from the top of the chart down to them, so the
     * chart can open the branch they are in.
     *
     * @return list<array{id: int, name: string, title: string|null, company: string|null, direct: int, total: int, opens: bool, file: string|null, path: list<int>}>
     */
    public function find(User $viewer, string $text, ?int $companyId = null): array
    {
        $text = trim($text);

        if (mb_strlen($text) < 2) {
            return [];
        }

        $chart = $this->chart($viewer, $companyId);

        if ($chart['reach'] === []) {
            return [];
        }

        $matches = User::query()
            ->whereIn('id', array_keys($chart['reach']))
            ->where('name', 'like', '%'.addcslashes($text, '%_\\').'%')
            ->orderBy('name')
            ->limit(self::SEARCH_LIMIT)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $parents = [];

        foreach ($chart['children'] as $parent => $children) {
            foreach ($children as $child) {
                $parents[$child] = $parent;
            }
        }

        $found = [];

        foreach ($this->nodes($viewer, $chart, $matches) as $node) {
            $path = [];
            $at = $parents[$node['id']] ?? 0;

            while ($at !== 0 && ! in_array($at, $path, true)) {
                array_unshift($path, $at);
                $at = $parents[$at] ?? 0;
            }

            $found[] = [...$node, 'path' => $path];
        }

        return $found;
    }

    /**
     * Who the person reaches and how the lines run between them, read once per request.
     *
     * @return array{people: array<int, array{manager: int|null, company: int|null}>, reach: array<int, true>, wide: bool, children: array<int, list<int>>, counts: array<int, array{direct: int, total: int}>}
     */
    private function chart(User $viewer, ?int $companyId): array
    {
        $key = $viewer->id.'|'.($companyId ?? '');

        if (isset($this->built[$key])) {
            return $this->built[$key];
        }

        $people = $this->people();
        $scope = $this->access->visible($viewer);
        $wide = ! $scope->isEmpty();
        $reach = [];

        if ($wide) {
            foreach ($people as $id => $person) {
                if ($scope->coversCompany($person['company'])) {
                    $reach[$id] = true;
                }
            }
        }

        $reach += $this->ownLine($viewer->id, $people);

        if ($wide && $companyId !== null && $scope->coversCompany($companyId)) {
            $companies = array_flip($this->withBranches($companyId));
            $reach = array_filter($reach, fn (bool $in, int $id): bool => isset($companies[$people[$id]['company'] ?? -1]), ARRAY_FILTER_USE_BOTH);
        }

        $names = User::query()->whereIn('id', array_keys($reach))->pluck('name', 'id');
        $children = [];

        foreach (array_keys($reach) as $id) {
            $manager = $people[$id]['manager'];
            $children[$manager !== null && isset($reach[$manager]) && $manager !== $id ? $manager : 0][] = $id;
        }

        $children = $this->breakLoops($children, array_keys($reach));

        foreach ($children as $parent => $ids) {
            usort($ids, fn (int $a, int $b): int => strcasecmp((string) ($names[$a] ?? ''), (string) ($names[$b] ?? '')) ?: $a <=> $b);
            $children[$parent] = $ids;
        }

        $counts = $wide ? $this->counts($children) : $this->counts($this->everyonesLines($people));

        return $this->built[$key] = ['people' => $people, 'reach' => $reach, 'wide' => $wide, 'children' => $children, 'counts' => $counts];
    }

    /**
     * Every active member of staff with their manager and company: three numbers a person, so thousands are cheap.
     *
     * @return array<int, array{manager: int|null, company: int|null}>
     */
    private function people(): array
    {
        return Departments::staff(User::query())
            ->leftJoin('employee_profiles', 'employee_profiles.user_id', '=', 'users.id')
            ->get(['users.id', 'users.reports_to_id', 'employee_profiles.company_id'])
            ->mapWithKeys(fn (User $row): array => [(int) $row->id => [
                'manager' => $row->reports_to_id === null ? null : (int) $row->reports_to_id,
                'company' => $row->company_id === null ? null : (int) $row->company_id,
            ]])
            ->all();
    }

    /**
     * A person's own line: their managers up to the top, the colleagues who share their manager, themselves and
     * everyone below them.
     *
     * @param  array<int, array{manager: int|null, company: int|null}>  $people
     * @return array<int, true>
     */
    private function ownLine(int $viewerId, array $people): array
    {
        if (! isset($people[$viewerId])) {
            return [];
        }

        $line = [$viewerId => true];
        $at = $people[$viewerId]['manager'];

        while ($at !== null && isset($people[$at]) && ! isset($line[$at])) {
            $line[$at] = true;
            $at = $people[$at]['manager'];
        }

        $reports = [];

        foreach ($people as $id => $person) {
            if ($person['manager'] !== null) {
                $reports[$person['manager']][] = $id;
            }
        }

        $manager = $people[$viewerId]['manager'];

        foreach ($manager === null ? [] : ($reports[$manager] ?? []) as $peer) {
            $line[$peer] = true;
        }

        $queue = [$viewerId];
        $walked = [$viewerId => true];

        while ($queue !== []) {
            foreach ($reports[array_pop($queue)] ?? [] as $report) {
                if (isset($walked[$report])) {
                    continue;
                }

                $walked[$report] = true;
                $line[$report] = true;
                $queue[] = $report;
            }
        }

        return $line;
    }

    /**
     * Everyone's reporting lines, for counting reports across the whole staff.
     *
     * @param  array<int, array{manager: int|null, company: int|null}>  $people
     * @return array<int, list<int>>
     */
    private function everyonesLines(array $people): array
    {
        $children = [];

        foreach ($people as $id => $person) {
            $manager = $person['manager'];
            $children[$manager !== null && isset($people[$manager]) && $manager !== $id ? $manager : 0][] = $id;
        }

        return $children;
    }

    /**
     * How many people report to each person directly and in all, counted once each even if the lines loop.
     *
     * @param  array<int, list<int>>  $children
     * @return array<int, array{direct: int, total: int}>
     */
    private function counts(array $children): array
    {
        $totals = [];
        $state = [];

        foreach (array_keys($children) as $start) {
            if ($start === 0 || isset($state[$start])) {
                continue;
            }

            $stack = [[$start, false]];

            while ($stack !== []) {
                [$id, $done] = array_pop($stack);

                if ($done) {
                    $total = 0;

                    foreach ($children[$id] ?? [] as $child) {
                        $total += 1 + ($totals[$child] ?? 0);
                    }

                    $totals[$id] = $total;
                    $state[$id] = 2;

                    continue;
                }

                if (isset($state[$id])) {
                    continue;
                }

                $state[$id] = 1;
                $stack[] = [$id, true];

                foreach ($children[$id] ?? [] as $child) {
                    if (! isset($state[$child])) {
                        $stack[] = [$child, false];
                    }
                }
            }
        }

        $counts = [];

        foreach ($children as $id => $ids) {
            if ($id !== 0) {
                $counts[$id] = ['direct' => count($ids), 'total' => $totals[$id] ?? count($ids)];
            }
        }

        return $counts;
    }

    /**
     * People whose lines run in a circle (A reports to B, B to A) are never reached from the top; the first of each
     * circle is put at the top instead, under nobody.
     *
     * @param  array<int, list<int>>  $children
     * @param  list<int>  $ids
     * @return array<int, list<int>>
     */
    private function breakLoops(array $children, array $ids): array
    {
        $reached = [];
        $queue = [0];

        while (true) {
            while ($queue !== []) {
                foreach ($children[array_pop($queue)] ?? [] as $child) {
                    if (! isset($reached[$child])) {
                        $reached[$child] = true;
                        $queue[] = $child;
                    }
                }
            }

            $stranded = array_values(array_filter($ids, fn (int $id): bool => ! isset($reached[$id])));

            if ($stranded === []) {
                return $children;
            }

            $first = $stranded[0];

            foreach ($children as $parent => $list) {
                $children[$parent] = array_values(array_filter($list, fn (int $id): bool => $id !== $first));
            }

            $children[0][] = $first;
            $reached[$first] = true;
            $queue = [$first];
        }
    }

    /** @return list<int> The company and every branch under it, however deep. */
    private function withBranches(int $companyId): array
    {
        $parents = HrCompany::query()->pluck('parent_id', 'id');
        $ids = [$companyId];

        for ($i = 0; $i < count($ids); $i++) {
            foreach ($parents as $id => $parent) {
                if ((int) $parent === $ids[$i] && ! in_array((int) $id, $ids, true)) {
                    $ids[] = (int) $id;
                }
            }
        }

        return $ids;
    }

    /**
     * What is shown of each person, in the order given. Their file opens for those who may read it.
     *
     * @param  array{people: array<int, array{manager: int|null, company: int|null}>, reach: array<int, true>, wide: bool, children: array<int, list<int>>, counts: array<int, array{direct: int, total: int}>}  $chart
     * @param  list<int>  $ids
     * @return list<array{id: int, name: string, title: string|null, company: string|null, direct: int, total: int, opens: bool, file: string|null}>
     */
    private function nodes(User $viewer, array $chart, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $rows = User::query()
            ->leftJoin('employee_profiles', 'employee_profiles.user_id', '=', 'users.id')
            ->whereIn('users.id', $ids)
            ->get(['users.id', 'users.name', 'users.reports_to_id', 'employee_profiles.designation', 'employee_profiles.company_id'])
            ->keyBy('id');
        $companies = HrCompany::query()->whereIn('id', $rows->pluck('company_id')->filter()->unique())->pluck('name', 'id');
        $scope = $this->access->visible($viewer);
        $nodes = [];

        foreach ($ids as $id) {
            $row = $rows->get($id);

            if ($row === null) {
                continue;
            }

            $reads = $id === $viewer->id || (int) $row->reports_to_id === $viewer->id || $scope->coversCompany($row->company_id === null ? null : (int) $row->company_id);

            $nodes[] = [
                'id' => $id,
                'name' => (string) $row->name,
                'title' => $row->designation,
                'company' => $row->company_id === null ? null : ($companies[$row->company_id] ?? null),
                'direct' => $chart['counts'][$id]['direct'] ?? 0,
                'total' => $chart['counts'][$id]['total'] ?? 0,
                'opens' => ($chart['children'][$id] ?? []) !== [],
                'file' => $reads ? route('hr.people.file', $id) : null,
            ];
        }

        return $nodes;
    }
}
