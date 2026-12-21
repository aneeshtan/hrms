<?php

namespace Database\Seeders\HrmsDemo;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * What every part of the HRMS demo seeder shares: "today", the random source, the companies, grades, departments and
 * people already written, and the helpers that turn attributes into stored rows through each model's casts (so
 * encrypted columns, dates and JSON are written exactly as the app writes them) and insert them in batches.
 *
 * A person is kept as a plain array while the seeder runs, for speed:
 * id, name, first, last, email, gender, unit (company or branch id), company (the company above a branch), country,
 * dept (department name), grade (code), level (ceo, exec, country, gm, head, manager, staff), designation, type
 * (employment type), joined, left (null while employed), active, manager (user id or null), dob, nationality, role.
 */
final class Demo
{
    public CarbonImmutable $today;

    /** The current time as stored in timestamp columns. */
    public string $now;

    /** @var array<int, array<string, mixed>> Companies and branches by id. */
    public array $companies = [];

    /** @var array<string, int> Company or branch id by short code. */
    public array $codes = [];

    /** @var array<string, int> Grade id by code. */
    public array $grades = [];

    /** @var array<string, int> Department id by name. */
    public array $departments = [];

    /** @var array<int, array<string, int>> Cost centre id by company id and department name. */
    public array $costCentres = [];

    /** @var array<int, array<string, mixed>> Everyone written, by user id. */
    public array $people = [];

    /** @var array<string, int> The sign-in personas' user ids by key. */
    public array $personas = [];

    /** @var array<int, int> HR people's user ids, by the company they look after (0 for the whole group). */
    public array $hrFor = [];

    public function __construct(public readonly int $staff, CarbonImmutable $today)
    {
        $this->today = $today;
        $this->now = CarbonImmutable::now()->format('Y-m-d H:i:s');
    }

    /** A share of the full-size volume, scaled to the number of staff asked for, never below $minimum. */
    public function scaled(int $atFullSize, int $minimum = 1): int
    {
        return max($minimum, (int) round($atFullSize * $this->staff / 2000));
    }

    public function rand(int $min, int $max): int
    {
        return mt_rand($min, $max);
    }

    public function chance(float $probability): bool
    {
        return mt_rand() / mt_getrandmax() < $probability;
    }

    /**
     * @template T
     *
     * @param  array<int|string, T>  $items
     * @return T
     */
    public function pick(array $items): mixed
    {
        $values = array_values($items);

        return $values[mt_rand(0, count($values) - 1)];
    }

    /**
     * A key chosen by weight.
     *
     * @param  array<string|int, int|float>  $weights
     */
    public function weighted(array $weights): string|int
    {
        $total = array_sum($weights);
        $roll = mt_rand() / mt_getrandmax() * $total;

        foreach ($weights as $key => $weight) {
            $roll -= $weight;

            if ($roll <= 0) {
                return $key;
            }
        }

        return array_key_last($weights);
    }

    /**
     * Up to $count distinct items, in a stable random order.
     *
     * @template T
     *
     * @param  array<int|string, T>  $items
     * @return list<T>
     */
    public function sample(array $items, int $count): array
    {
        $values = array_values($items);
        $this->shuffle($values);

        return array_slice($values, 0, max(0, $count));
    }

    /** @param  array<int, mixed>  $items */
    public function shuffle(array &$items): void
    {
        for ($i = count($items) - 1; $i > 0; $i--) {
            $j = mt_rand(0, $i);
            [$items[$i], $items[$j]] = [$items[$j], $items[$i]];
        }
    }

    /** A rating on a rough bell curve from 1 to 5, to one decimal. */
    public function bell(float $mean = 3.3, float $spread = 0.6): float
    {
        $sum = 0.0;

        for ($i = 0; $i < 6; $i++) {
            $sum += mt_rand() / mt_getrandmax();
        }

        $value = $mean + ($sum - 3.0) * $spread * 1.4;

        return round(max(1.0, min(5.0, $value)), 1);
    }

    /** A made-up code of capital letters and digits, without the letters and digits that are easy to mix up. */
    public function code(int $length): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $code = '';

        for ($i = 0; $i < $length; $i++) {
            $code .= $alphabet[mt_rand(0, strlen($alphabet) - 1)];
        }

        return $code;
    }

    /** A version 4 UUID drawn from the seeded random source, so a rebuild writes the same ids. */
    public function uuid(): string
    {
        $hex = '';

        for ($i = 0; $i < 8; $i++) {
            $hex .= sprintf('%04x', mt_rand(0, 0xFFFF));
        }

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-4'.substr($hex, 13, 3).'-'.dechex(8 + mt_rand(0, 3)).substr($hex, 17, 3).'-'.substr($hex, 20, 12);
    }

    /** A moment on a day, at a working hour, as stored in timestamp columns. */
    public function at(CarbonImmutable $day, ?int $hour = null): string
    {
        return $day->setTime($hour ?? mt_rand(8, 17), mt_rand(0, 59), mt_rand(0, 59))->format('Y-m-d H:i:s');
    }

    /**
     * The stored form of a row: the attributes set on the model, with its casts applied (encrypted text, dates, JSON),
     * plus the timestamps unless the table has none.
     *
     * @param  class-string<Model>  $model
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public function row(string $model, array $attributes, string|false|null $createdAt = null): array
    {
        $instance = new $model;
        $instance->forceFill($attributes);
        $stored = $instance->getAttributes();

        if ($createdAt !== false && $instance->usesTimestamps()) {
            $stored['created_at'] ??= $createdAt ?? $this->now;
            $stored['updated_at'] ??= $stored['created_at'];
        }

        return $stored;
    }

    /**
     * Inserts rows in batches sized to stay under the database's limit on bound values. A column some rows leave out
     * is written as null in those rows, so every row lines up with the same columns.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public function insert(string $table, array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $keys = [];

        foreach ($rows as $row) {
            $keys += array_fill_keys(array_keys($row), null);
        }

        foreach ($rows as $index => $row) {
            if (array_keys($row) !== array_keys($keys)) {
                $rows[$index] = array_replace($keys, $row);
            }
        }

        $columns = max(1, count($keys));
        $size = max(1, intdiv(30000, $columns));

        foreach (array_chunk($rows, $size) as $chunk) {
            DB::table($table)->insert($chunk);
        }
    }

    /** @param  array<string, mixed>  $values */
    public function insertGetId(string $table, array $values): int
    {
        return (int) DB::table($table)->insertGetId($values);
    }

    /** A persona's account. */
    public function persona(string $key): User
    {
        return User::query()->findOrFail($this->personas[$key]);
    }

    /**
     * The people of the group still employed, optionally of some companies or branches.
     *
     * @param  list<int>|null  $units
     * @return array<int, array<string, mixed>>
     */
    public function active(?array $units = null): array
    {
        return array_filter($this->people, fn (array $person): bool => $person['active'] && ($units === null || in_array($person['unit'], $units, true)));
    }

    /**
     * A company and its branches.
     *
     * @return list<int>
     */
    public function withBranches(int $companyId): array
    {
        return [$companyId, ...array_keys(array_filter($this->companies, fn (array $company): bool => $company['parent'] === $companyId))];
    }

    /**
     * The working days from $from to $to of a company's working week, holidays left out.
     *
     * @param  array<string, true>  $holidays  Holiday dates (Y-m-d) of the company's country.
     */
    public static function workingDays(CarbonImmutable $from, CarbonImmutable $to, string $pattern, array $holidays): float
    {
        $count = 0;

        for ($day = $from; $day->lessThanOrEqualTo($to); $day = $day->addDay()) {
            if (self::isWorkingDay($day, $pattern) && ! isset($holidays[$day->toDateString()])) {
                $count++;
            }
        }

        return (float) $count;
    }

    public static function isWorkingDay(CarbonImmutable $day, string $pattern): bool
    {
        $weekday = $day->dayOfWeekIso;

        return match ($pattern) {
            'sun_thu' => $weekday === 7 || $weekday <= 4,
            'mon_sat' => $weekday <= 6,
            default => $weekday <= 5,
        };
    }
}
