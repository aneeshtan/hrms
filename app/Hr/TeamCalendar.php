<?php

namespace App\Hr;

use App\Hr\Access\Scope;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Team\Departments;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The team calendar: one row a person and one column a day, with their leave.
 *
 * HR see the people they look after, and a country or general manager with a viewer grant reads the people it
 * covers; both also see themselves and their direct reports. A reporting manager sees themselves and their direct
 * reports; nobody else opens it. Only HR, for the people they do HR for, are told the kind of leave; managers and
 * viewers see "Leave", as on the Reports page. Rows come a page of PER_PAGE people at a time, filtered by company and
 * name in the database.
 */
final class TeamCalendar
{
    /** The longest period one page shows, in days. */
    public const MAX_DAYS = 42;

    /** People a page. */
    public const PER_PAGE = 50;

    public function __construct(private readonly HrAccess $access) {}

    public function canOpen(User $viewer): bool
    {
        return $this->access->manages($viewer)
            || $this->access->isViewer($viewer)
            || User::query()->where('reports_to_id', $viewer->id)->where('is_active', true)->exists();
    }

    /** Whether the viewer reads people through HR work or a viewer grant, and so is offered the company filter. */
    public function readsScope(User $viewer): bool
    {
        return ! $this->access->visible($viewer)->isEmpty();
    }

    /**
     * The people whose rows the viewer may see, narrowed to a company (with its branches) and a name when given.
     *
     * @return Builder<User>
     */
    public function peopleQuery(User $viewer, ?int $companyId = null, ?string $search = null): Builder
    {
        $staff = Departments::staff(User::query());
        $scope = $this->access->visible($viewer);

        if (! $scope->isAll()) {
            $staff->where(fn ($people) => $people
                ->where(fn ($inScope) => $scope->isEmpty() ? $inScope->whereRaw('1 = 0') : $scope->constrainUsers($inScope))
                ->orWhere('reports_to_id', $viewer->id)
                ->orWhere('id', $viewer->id));
        }

        app(CompanyFilter::class)->constrain($staff, $companyId);
        $search = trim((string) $search);

        return $staff->when($search !== '', fn ($query) => $query->where('name', 'like', '%'.addcslashes($search, '%_\\').'%'));
    }

    /**
     * Every person whose row the viewer sees, by name.
     *
     * @return Collection<int, User>
     */
    public function people(User $viewer): Collection
    {
        return $this->peopleQuery($viewer)->orderBy('name')->orderBy('id')->get(['id', 'name', 'reports_to_id']);
    }

    /**
     * One page of rows.
     *
     * @param  array{company?: int|null, search?: string|null, page?: int}  $filters
     * @return array{days: list<array{date: string, weekday: string, day: string, number: string, weekend: bool, today: bool}>, rows: list<array{id: int, name: string, cells: array<string, list<array{kind: string, label: string, time: string, detail: string}>>}>, empty: bool, people: LengthAwarePaginator<int, User>}
     */
    public function build(User $viewer, CarbonImmutable $from, CarbonImmutable $to, array $filters = []): array
    {
        $zone = (string) config('app.schedule_timezone', 'Asia/Dubai');
        $today = CarbonImmutable::now($zone)->toDateString();
        $from = CarbonImmutable::parse($from->toDateString(), $zone);
        $to = CarbonImmutable::parse($to->toDateString(), $zone);
        $to = $to->lt($from) ? $from : $to->min($from->addDays(self::MAX_DAYS - 1));

        $days = [];
        for ($day = $from; $day->lte($to); $day = $day->addDay()) {
            $days[] = [
                'date' => $day->toDateString(),
                'weekday' => $day->format('D'),
                'day' => $day->format('j M'),
                'number' => $day->format('j'),
                'weekend' => $day->isWeekend(),
                'today' => $day->toDateString() === $today,
            ];
        }

        $page = $this->peopleQuery($viewer, $filters['company'] ?? null, $filters['search'] ?? null)
            ->orderBy('name')->orderBy('id')
            ->paginate(self::PER_PAGE, ['id', 'name', 'reports_to_id'], 'page', max(1, (int) ($filters['page'] ?? 1)))
            ->withQueryString();
        $people = $page->getCollection();
        $ids = $people->pluck('id')->all();
        $cells = [];
        $add = function (int $userId, string $date, array $entry) use (&$cells): void {
            $cells[$userId][$date][] = $entry;
        };

        $this->leave($ids, $from, $to, $this->withKind($this->access->managed($viewer), $ids), $add);

        $order = ['leave' => 0, 'leave_waiting' => 0];
        $rows = $people->map(function (User $person) use ($cells, $order): array {
            $own = $cells[$person->id] ?? [];
            foreach ($own as &$entries) {
                usort($entries, static fn (array $a, array $b): int => [$order[$a['kind']], $a['time']] <=> [$order[$b['kind']], $b['time']]);
            }

            return ['id' => $person->id, 'name' => (string) $person->name, 'cells' => $own];
        })->values()->all();

        return ['days' => $days, 'rows' => $rows, 'empty' => $cells === [], 'people' => $page];
    }

    /**
     * The people of the page whose kind of leave the viewer is told: those they do HR for.
     *
     * @param  list<int>  $ids
     * @return array<int, true>
     */
    private function withKind(Scope $managed, array $ids): array
    {
        if ($managed->isEmpty() || $ids === []) {
            return [];
        }

        return array_fill_keys($managed->constrainUsers(User::query()->whereIn('id', $ids))->pluck('id')->all(), true);
    }

    /**
     * Approved leave, and leave still waiting for a decision, on each working day it covers.
     *
     * @param  list<int>  $ids
     * @param  array<int, true>  $withKind  The people whose kind of leave is shown.
     */
    private function leave(array $ids, CarbonImmutable $from, CarbonImmutable $to, array $withKind, callable $add): void
    {
        $requests = LeaveRequest::query()->whereIn('user_id', $ids)
            ->whereIn('status', [LeaveStatus::Approved->value, LeaveStatus::Pending->value])
            ->whereDate('starts_on', '<=', $to->toDateString())
            ->whereDate('ends_on', '>=', $from->toDateString())
            ->orderBy('starts_on')->get();

        foreach ($requests as $request) {
            $waiting = $request->status === LeaveStatus::Pending;
            $label = (isset($withKind[$request->user_id]) ? $request->type->label() : 'Leave').($request->half_day ? ' (half day)' : '');
            $first = CarbonImmutable::parse(max($request->starts_on->toDateString(), $from->toDateString()));
            $last = CarbonImmutable::parse(min($request->ends_on->toDateString(), $to->toDateString()));

            for ($day = $first; $day->lte($last); $day = $day->addDay()) {
                if ($day->isWeekend()) {
                    continue;
                }
                $add($request->user_id, $day->toDateString(), [
                    'kind' => $waiting ? 'leave_waiting' : 'leave',
                    'label' => $label,
                    'time' => '',
                    'detail' => $waiting ? 'Asked for, not yet decided' : 'Approved leave',
                ]);
            }
        }
    }
}
