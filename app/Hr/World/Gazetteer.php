<?php

namespace App\Hr\World;

use Illuminate\Support\Str;

/**
 * Where a city is on the Earth, from the country code and the city as HR typed it on a company or a trip. The places
 * are Natural Earth's populated places (public domain), kept in resources/data/world-places.json by country. A city
 * that is not found is put at the country's capital and marked as approximate, so the map can say so.
 */
final class Gazetteer
{
    /** @var array<string, array{n: string, c: array{0: float, 1: float, 2: string}, p: array<string, array{0: float, 1: float, 2: string}>}>|null */
    private ?array $countries = null;

    /**
     * @return array{lat: float, lng: float, place: string, country_name: string, exact: bool}|null Null when the country is unknown.
     */
    public function locate(?string $country, ?string $city): ?array
    {
        $entry = $this->countries()[strtoupper(trim((string) $country))] ?? null;

        if ($entry === null) {
            return null;
        }

        $spot = $this->city($entry['p'], (string) $city);
        [$lat, $lng, $place] = $spot ?? $entry['c'];

        return ['lat' => (float) $lat, 'lng' => (float) $lng, 'place' => (string) $place, 'country_name' => $entry['n'], 'exact' => $spot !== null];
    }

    public function countryName(?string $country): ?string
    {
        return $this->countries()[strtoupper(trim((string) $country))]['n'] ?? null;
    }

    /**
     * The city by its name without accents, spaces or case; else the closest spelling within two letters, so
     * "Jebel Ali" finds "Jabal Ali".
     *
     * @param  array<string, array{0: float, 1: float, 2: string}>  $places
     * @return array{0: float, 1: float, 2: string}|null
     */
    private function city(array $places, string $city): ?array
    {
        $key = self::key($city);

        if ($key === '') {
            return null;
        }

        if (isset($places[$key])) {
            return $places[$key];
        }

        if (strlen($key) < 5) {
            return null;
        }

        $closest = null;
        $closestDistance = 3;

        foreach ($places as $name => $spot) {
            $name = (string) $name;

            if (abs(strlen($name) - strlen($key)) > 2) {
                continue;
            }

            $distance = levenshtein($key, $name);

            if ($distance < $closestDistance) {
                $closest = $spot;
                $closestDistance = $distance;
            }
        }

        return $closest;
    }

    private static function key(string $name): string
    {
        return (string) preg_replace('/[^a-z0-9]+/', '', strtolower(Str::ascii($name)));
    }

    /** @return array<string, array{n: string, c: array{0: float, 1: float, 2: string}, p: array<string, array{0: float, 1: float, 2: string}>}> */
    private function countries(): array
    {
        return $this->countries ??= (array) json_decode((string) file_get_contents(resource_path('data/world-places.json')), true);
    }
}
