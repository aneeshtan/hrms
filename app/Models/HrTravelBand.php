<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A band of grades in the travel policy, such as A–E, and the class it flies: one class up to a flight length and,
 * when a length is set, another class on longer flights.
 *
 * @property string $name
 * @property string $grades
 * @property string $short_flight_class
 * @property string $long_flight_class
 * @property string|null $long_flight_hours
 * @property int $sort_order
 * @property bool $is_example
 */
class HrTravelBand extends Model
{
    /** The classes of travel, cheapest first. */
    public const CLASSES = ['economy' => 'Economy', 'premium_economy' => 'Premium economy', 'business' => 'Business'];

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'long_flight_hours' => 'decimal:2',
            'sort_order' => 'integer',
            'is_example' => 'boolean',
        ];
    }

    /**
     * The grade codes in the band, upper case. "A-E" is read as every letter from A to E; anything else is a list
     * separated by commas.
     *
     * @return list<string>
     */
    public function gradeCodes(): array
    {
        $codes = [];

        foreach (explode(',', $this->grades) as $part) {
            $part = strtoupper(trim(str_replace(['–', '—'], '-', $part)));

            if (preg_match('/^([A-Z])\s*-\s*([A-Z])$/', $part, $range) === 1 && $range[1] <= $range[2]) {
                $codes = [...$codes, ...range($range[1], $range[2])];
            } elseif ($part !== '') {
                $codes[] = $part;
            }
        }

        return array_values(array_unique($codes));
    }

    public function covers(?string $gradeCode): bool
    {
        return $gradeCode !== null && in_array(strtoupper(trim($gradeCode)), $this->gradeCodes(), true);
    }

    /** The class this band flies on a flight of the given length. */
    public function classFor(?float $flightHours): string
    {
        if ($this->long_flight_hours !== null && $flightHours !== null && $flightHours > (float) $this->long_flight_hours) {
            return $this->long_flight_class;
        }

        return $this->short_flight_class;
    }

    /** Where a class sits from cheapest (0) to dearest. */
    public static function rank(string $class): int
    {
        $rank = array_search($class, array_keys(self::CLASSES), true);

        return $rank === false ? 0 : $rank;
    }
}
