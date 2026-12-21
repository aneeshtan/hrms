<?php

namespace App\Team;

use App\Models\Department;
use App\Models\OfficeLayout;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * An office floor plan: rooms, furniture and seats on a 1200 × 840 plan, and who or which department each seat is for.
 * Each company or branch has a plan of its own (App\Hr\Office\SiteFloor), stored on the row that carries its company
 * id and starting from a plan drawn for its headcount until someone saves a change.
 *
 * A change arrives as a list of operations, each putting one item in place or taking one away, so two people editing at
 * the same time keep each other's work. A person sits at one seat at most.
 */
class OfficeFloor
{
    public const WIDTH = 1200;

    public const HEIGHT = 840;

    /** Positions and sizes snap to this many plan units. */
    public const GRID = 10;

    /** A seat is a desk and its chair, always this size. */
    public const SEAT_SIZE = 60;

    public const MAX_ITEMS = 400;

    public const TYPES = ['seat', 'room', 'fixture'];

    public const ROOM_KINDS = ['office', 'meeting', 'service', 'zone'];

    public const FIXTURE_KINDS = ['table', 'sofa', 'storage', 'plant', 'counter', 'tv'];

    /** The version an open page compares with its own to know whether to draw the plan again. */
    public function version(int $companyId): int
    {
        return (int) $this->stored($companyId)?->version;
    }

    /**
     * The saved plan of one company or branch, or its starter plan while nothing is saved, with every seat's person and
     * department cleared unless they are among those given.
     *
     * @param  list<array<string, mixed>>  $starter  The plan to show while nothing is saved.
     * @param  list<int>  $memberIds  The people who may be seated on this plan.
     * @param  list<int>  $departmentIds
     * @return array{version: int, items: list<array<string, mixed>>}
     */
    public function siteItems(int $companyId, array $starter, array $memberIds, array $departmentIds): array
    {
        $layout = $this->stored($companyId);

        return [
            'version' => $layout instanceof OfficeLayout ? $layout->version : 0,
            'items' => $this->withKnownSeats($layout instanceof OfficeLayout ? $this->items($layout->items) : $starter, $memberIds, $departmentIds),
        ];
    }

    /**
     * Saves a list of changes over the plan as it is now and returns the new version. With a company id the changes go
     * to that company's or branch's own plan, which starts from $starter while nothing is saved.
     *
     * @param  list<array{op: string, id: string, item?: array<string, mixed>}>  $operations
     * @param  list<array<string, mixed>>|null  $starter
     */
    public function apply(array $operations, User $by, int $companyId, array $starter): int
    {
        return DB::transaction(function () use ($operations, $by, $companyId, $starter): int {
            $layout = $this->stored($companyId, lock: true)
                ?? new OfficeLayout(['company_id' => $companyId, 'items' => $starter, 'version' => 0]);

            $items = [];
            foreach ($this->items($layout->items) as $item) {
                $items[$item['id']] = $item;
            }

            foreach ($operations as $operation) {
                $id = (string) $operation['id'];

                if ($operation['op'] === 'remove') {
                    unset($items[$id]);

                    continue;
                }

                $item = self::item(['id' => $id] + (array) ($operation['item'] ?? []));
                abort_if(! isset($items[$id]) && count($items) >= self::MAX_ITEMS, 422, 'The plan is full. Remove something before adding more.');

                if ($item['type'] === 'seat' && $item['user_id'] !== null) {
                    foreach ($items as $otherId => $other) {
                        if ($otherId !== $id && $other['type'] === 'seat' && $other['user_id'] === $item['user_id']) {
                            $items[$otherId]['user_id'] = null;
                        }
                    }
                }

                $items[$id] = $item;
            }

            $layout->fill(['items' => array_values($items), 'version' => $layout->version + 1, 'updated_by' => $by->id])->save();

            return $layout->version;
        });
    }

    /**
     * One item in the shape the plan stores: whole numbers on the grid and inside the plan, and only the fields its
     * type has.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    public static function item(array $raw): array
    {
        $type = in_array($raw['type'] ?? null, self::TYPES, true) ? $raw['type'] : 'fixture';
        $isSeat = $type === 'seat';
        $snap = fn (mixed $value): int => (int) (round(((int) $value) / self::GRID) * self::GRID);

        $width = $isSeat ? self::SEAT_SIZE : max(2 * self::GRID, min(self::WIDTH, $snap($raw['w'] ?? 100)));
        $height = $isSeat ? self::SEAT_SIZE : max(2 * self::GRID, min(self::HEIGHT, $snap($raw['h'] ?? 100)));
        $text = function (mixed $value, int $max): ?string {
            $value = trim(preg_replace('/\s+/u', ' ', (string) ($value ?? '')) ?? '');

            return $value === '' ? null : mb_substr($value, 0, $max);
        };

        $item = [
            'id' => (string) $raw['id'],
            'type' => $type,
            'x' => max(0, min(self::WIDTH - $width, $snap($raw['x'] ?? 0))),
            'y' => max(0, min(self::HEIGHT - $height, $snap($raw['y'] ?? 0))),
            'w' => $width,
            'h' => $height,
            'label' => $text($raw['label'] ?? null, 60),
        ];

        if ($isSeat) {
            $userId = isset($raw['user_id']) ? (int) $raw['user_id'] : null;
            $departmentId = isset($raw['department_id']) ? (int) $raw['department_id'] : null;

            return $item + [
                'r' => in_array((int) ($raw['r'] ?? 0), [0, 90, 180, 270], true) ? (int) $raw['r'] : 0,
                'user_id' => $userId,
                'person' => $userId === null ? $text($raw['person'] ?? null, 80) : null,
                'department_id' => $departmentId,
                'department' => $departmentId === null ? $text($raw['department'] ?? null, 80) : null,
            ];
        }

        $kinds = $type === 'room' ? self::ROOM_KINDS : self::FIXTURE_KINDS;

        return $item + ['kind' => in_array($raw['kind'] ?? null, $kinds, true) ? $raw['kind'] : $kinds[0]];
    }

    /** The saved row of one company's or branch's plan. */
    private function stored(int $companyId, bool $lock = false): ?OfficeLayout
    {
        return OfficeLayout::query()->when($lock, fn ($rows) => $rows->lockForUpdate())->where('company_id', $companyId)->first();
    }

    /**
     * The items with each seat's person and department kept only when they are among those given.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  list<int>  $memberIds
     * @param  list<int>  $departmentIds
     * @return list<array<string, mixed>>
     */
    private function withKnownSeats(array $items, array $memberIds, array $departmentIds): array
    {
        $members = array_flip($memberIds);
        $departments = array_flip($departmentIds);

        return array_map(function (array $item) use ($members, $departments): array {
            if ($item['type'] === 'seat') {
                $item['user_id'] = $item['user_id'] !== null && isset($members[$item['user_id']]) ? $item['user_id'] : null;
                $item['department_id'] = $item['department_id'] !== null && isset($departments[$item['department_id']]) ? $item['department_id'] : null;
            }

            return $item;
        }, $items);
    }

    /**
     * Stored items in today's shape, whatever was saved.
     *
     * @param  array<int, mixed>|null  $stored
     * @return list<array<string, mixed>>
     */
    private function items(?array $stored): array
    {
        $items = [];
        foreach ($stored ?? [] as $raw) {
            if (is_array($raw) && is_string($raw['id'] ?? null) && $raw['id'] !== '') {
                $items[] = self::item($raw);
            }
        }

        return $items;
    }
}
