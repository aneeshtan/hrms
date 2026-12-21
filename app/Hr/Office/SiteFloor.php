<?php

namespace App\Hr\Office;

use App\Models\Department;
use App\Models\HrCompany;
use App\Models\User;
use App\Team\Departments;
use App\Team\OfficeFloor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The floor plan of one company or branch (a site) on the Live office page, stored by App\Team\OfficeFloor on a row
 * of its own for the site.
 *
 * The people who can be seated are the active staff whose employee file places them in this very unit. Until someone
 * saves a change, the site shows a starter plan drawn for its headcount: a band of rooms along the back wall (meeting
 * rooms, a manager's office, pantry, toilets and reception) and desks in pods of four, with everyone seated by
 * department in name order. A site with more people than desks fits gets as many desks as the floor holds; the rest
 * are listed as not on the plan until HR adds desks or seats them elsewhere.
 */
final class SiteFloor
{
    /** The most people of one site read for a plan; a site is a company or branch, never the whole group. */
    public const MAX_PEOPLE = 1000;

    /** Desks come in pods of four, two facing two, laid out on this grid below the band of rooms. */
    private const POD = 120;

    private const POD_STEP_X = 170;

    private const POD_STEP_Y = 170;

    private const PODS_ACROSS = 7;

    private const POD_ROWS = 4;

    private const DESKS_FROM_Y = 200;

    public function __construct(private readonly OfficeFloor $floor) {}

    /** The desks a starter plan holds at most: every pod, the manager's office and reception. */
    public static function capacity(): int
    {
        return self::PODS_ACROSS * self::POD_ROWS * 4 + 2;
    }

    /**
     * Active staff placed in this unit, without machine accounts.
     *
     * @return Builder<User>
     */
    public function membersQuery(HrCompany|int $site): Builder
    {
        $siteId = $site instanceof HrCompany ? $site->id : $site;

        return Departments::staff(User::query())
            ->whereIn('users.id', fn ($profiles) => $profiles->select('user_id')->from('employee_profiles')->where('company_id', $siteId));
    }

    /**
     * The people who can be seated, in the order a starter plan seats them: by department, then by name.
     *
     * @return Collection<int, User>
     */
    public function members(HrCompany $site): Collection
    {
        return $this->membersQuery($site)
            ->with(['department:id,name,archived_at', 'employeeProfile:id,user_id,company_id,designation,gender,joined_on,left_on,date_of_birth'])
            ->orderBy('name')
            ->limit(self::MAX_PEOPLE)
            ->get()
            ->sortBy(fn (User $member): string => ($member->department && ! $member->department->isArchived() ? '0'.$member->department->name : '1').'|'.$member->name)
            ->values();
    }

    /**
     * The site's plan with the people and departments that can be put on a seat, in the shape the Office layout tab
     * reads (OfficeFloor::forTeam).
     *
     * @param  Collection<int, User>|null  $members  members() of the site, when already read.
     * @return array{version: int, size: array{width: int, height: int, grid: int, seat: int}, items: list<array<string, mixed>>, people: list<array{id: int, name: string, title: string, department_id: int|null}>, departments: list<array{id: int, name: string}>, site: array{id: int, name: string}, capacity: int}
     */
    public function forSite(HrCompany $site, ?Collection $members = null): array
    {
        $members ??= $this->members($site);
        $departments = Department::query()->active()->ordered()->get(['id', 'name']);
        $plan = $this->floor->siteItems($site->id, $this->starter($members), $members->modelKeys(), $departments->modelKeys());

        return [
            'version' => $plan['version'],
            'size' => ['width' => OfficeFloor::WIDTH, 'height' => OfficeFloor::HEIGHT, 'grid' => OfficeFloor::GRID, 'seat' => OfficeFloor::SEAT_SIZE],
            'items' => $plan['items'],
            'people' => $members->map(fn (User $member): array => [
                'id' => $member->id,
                'name' => (string) $member->name,
                'title' => (string) ($member->employeeProfile?->designation ?: $member->role?->label()),
                'department_id' => $member->department && ! $member->department->isArchived() ? $member->department_id : null,
            ])->values()->all(),
            'departments' => $departments->map(fn (Department $department): array => ['id' => $department->id, 'name' => $department->name])->all(),
            'site' => ['id' => $site->id, 'name' => (string) $site->name],
            'capacity' => self::capacity(),
        ];
    }

    public function version(HrCompany $site): int
    {
        return $this->floor->version($site->id);
    }

    /**
     * Saves changes to the site's plan; while nothing is saved they go over the starter plan the page showed.
     *
     * @param  list<array{op: string, id: string, item?: array<string, mixed>}>  $operations
     */
    public function apply(HrCompany $site, array $operations, User $by): int
    {
        return $this->floor->apply($operations, $by, $site->id, $this->starter($this->members($site)));
    }

    /**
     * The plan a site starts from: the band of rooms and as many pods of four desks as its people need, up to what the
     * floor holds, centred on the floor, with the people seated in the order given.
     *
     * @param  Collection<int, User>  $members
     * @return list<array<string, mixed>>
     */
    public function starter(Collection $members): array
    {
        return self::seated(self::starterItems($members->count()), $members->modelKeys());
    }

    /**
     * A plan with people put on its desks in the order given: the desks of the pods row by row, then the manager's
     * office and reception. Seats already taken, and people beyond the seats there are, are left as they are.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  list<int>  $userIds
     * @return list<array<string, mixed>>
     */
    public static function seated(array $items, array $userIds): array
    {
        $queue = array_values($userIds);
        $free = fn (array $item): bool => $item['type'] === 'seat' && ($item['user_id'] ?? null) === null;

        foreach ($items as $index => $item) {
            if ($queue !== [] && $free($item) && str_starts_with($item['id'], 'seat-r')) {
                $items[$index]['user_id'] = array_shift($queue);
            }
        }

        foreach (['seat-manager', 'seat-reception'] as $id) {
            foreach ($items as $index => $item) {
                if ($queue !== [] && $item['id'] === $id && $free($item)) {
                    $items[$index]['user_id'] = array_shift($queue);
                }
            }
        }

        return $items;
    }

    /**
     * The starter plan for a headcount, nobody seated. Every item sits on the grid, inside the plan, with an id of its own.
     *
     * @return list<array<string, mixed>>
     */
    public static function starterItems(int $headcount): array
    {
        $rooms = [
            ['room-meeting', 0, 0, 240, 160, 'Meeting room', 'meeting'],
            ['room-manager', 240, 0, 180, 160, "Manager's office", 'office'],
            ['room-huddle', 420, 0, 160, 160, 'Small meeting room', 'meeting'],
            ['room-pantry', 580, 0, 200, 160, 'Pantry', 'service'],
            ['room-toilets', 780, 0, 160, 160, 'Toilets', 'service'],
            ['room-reception', 940, 0, 260, 160, 'Reception', 'zone'],
        ];
        $fixtures = [
            ['fix-meeting-table', 50, 50, 140, 60, 'Meeting table', 'table'],
            ['fix-huddle-table', 460, 60, 80, 50, null, 'table'],
            ['fix-pantry-counter', 600, 10, 150, 30, 'Counter', 'counter'],
            ['fix-reception-sofa', 1110, 30, 70, 110, null, 'sofa'],
        ];
        $seats = [
            ['seat-manager', 300, 40, 180, 'Manager'],
            ['seat-reception', 1000, 60, 90, 'Reception'],
        ];

        $pods = max(2, min(self::PODS_ACROSS * self::POD_ROWS, (int) ceil(max(0, $headcount) / 4)));
        $rows = (int) ceil($pods / self::PODS_ACROSS);
        $across = (int) ceil($pods / $rows);
        $blockWidth = $across * self::POD + ($across - 1) * (self::POD_STEP_X - self::POD);
        $left = (int) (round((OfficeFloor::WIDTH - $blockWidth) / 2 / OfficeFloor::GRID) * OfficeFloor::GRID);
        $placed = 0;

        for ($row = 0; $row < $rows; $row++) {
            for ($column = 0; $column < $across && $placed < $pods; $column++, $placed++) {
                $x = $left + $column * self::POD_STEP_X;
                $y = self::DESKS_FROM_Y + $row * self::POD_STEP_Y;
                $pod = 'seat-r'.($row + 1).'c'.($column + 1).'-';
                $seats[] = [$pod.'1', $x, $y, 180, 'Workstation'];
                $seats[] = [$pod.'2', $x + OfficeFloor::SEAT_SIZE, $y, 180, 'Workstation'];
                $seats[] = [$pod.'3', $x, $y + OfficeFloor::SEAT_SIZE, 0, 'Workstation'];
                $seats[] = [$pod.'4', $x + OfficeFloor::SEAT_SIZE, $y + OfficeFloor::SEAT_SIZE, 0, 'Workstation'];
            }
        }

        if ($left >= 60) {
            $fixtures[] = ['fix-plant-left', $left - 50, self::DESKS_FROM_Y, 40, 50, null, 'plant'];
            $fixtures[] = ['fix-plant-right', OfficeFloor::WIDTH - $left + 10, self::DESKS_FROM_Y, 40, 50, null, 'plant'];
        }

        return [
            ...array_map(fn (array $room): array => OfficeFloor::item(['id' => $room[0], 'type' => 'room', 'x' => $room[1], 'y' => $room[2], 'w' => $room[3], 'h' => $room[4], 'label' => $room[5], 'kind' => $room[6]]), $rooms),
            ...array_map(fn (array $fixture): array => OfficeFloor::item(['id' => $fixture[0], 'type' => 'fixture', 'x' => $fixture[1], 'y' => $fixture[2], 'w' => $fixture[3], 'h' => $fixture[4], 'label' => $fixture[5], 'kind' => $fixture[6]]), $fixtures),
            ...array_map(fn (array $seat): array => OfficeFloor::item(['id' => $seat[0], 'type' => 'seat', 'x' => $seat[1], 'y' => $seat[2], 'r' => $seat[3], 'label' => $seat[4]]), $seats),
        ];
    }
}
