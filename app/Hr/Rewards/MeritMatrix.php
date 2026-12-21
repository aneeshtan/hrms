<?php

namespace App\Hr\Rewards;

/**
 * The bands rewards are worked out with. A merit matrix gives the merit increase in percent for a rating band and a
 * compa-ratio band; the bonus multiplier gives the share of the bonus months paid for a rating band. A missing
 * compa-ratio counts as the middle band; a missing rating gives no merit and the "no rating" bonus multiplier.
 */
final class MeritMatrix
{
    /** Rating bands of the merit matrix, by the lowest rating in each. */
    public const RATING_BANDS = [
        'r1' => ['from' => 0.0, 'label' => 'Below 2'],
        'r2' => ['from' => 2.0, 'label' => '2 to 2.9'],
        'r3' => ['from' => 3.0, 'label' => '3 to 3.4'],
        'r4' => ['from' => 3.5, 'label' => '3.5 to 3.9'],
        'r5' => ['from' => 4.0, 'label' => '4 to 4.4'],
        'r6' => ['from' => 4.5, 'label' => '4.5 and above'],
    ];

    public const COMPA_BANDS = ['low' => 'Compa-ratio below 0.9', 'mid' => '0.9 to 1.1', 'high' => 'Above 1.1'];

    /** The merit increase in percent: nothing below a rating of 2, up to 8% for the top rating paid low in range. */
    public const DEFAULT = [
        'r1' => ['low' => 0.0, 'mid' => 0.0, 'high' => 0.0],
        'r2' => ['low' => 2.0, 'mid' => 1.5, 'high' => 1.0],
        'r3' => ['low' => 4.0, 'mid' => 3.0, 'high' => 2.0],
        'r4' => ['low' => 5.0, 'mid' => 4.0, 'high' => 3.0],
        'r5' => ['low' => 6.5, 'mid' => 5.0, 'high' => 4.0],
        'r6' => ['low' => 8.0, 'mid' => 6.5, 'high' => 5.0],
    ];

    /** Rating bands of the bonus multiplier, by the lowest rating in each. */
    public const BONUS_BANDS = [
        'b1' => ['from' => 0.0, 'label' => 'Below 2'],
        'b2' => ['from' => 2.0, 'label' => '2 to 2.9'],
        'b3' => ['from' => 3.0, 'label' => '3 to 3.9'],
        'b4' => ['from' => 4.0, 'label' => '4 to 4.4'],
        'b5' => ['from' => 4.5, 'label' => '4.5 and above'],
    ];

    /** The bonus multiplier of each band, and of someone with no rating. */
    public const DEFAULT_MULTIPLIERS = ['b1' => 0.0, 'b2' => 0.5, 'b3' => 1.0, 'b4' => 1.25, 'b5' => 1.5, 'none' => 1.0];

    public static function ratingBand(?float $rating): ?string
    {
        return self::band(self::RATING_BANDS, $rating);
    }

    public static function compaBand(?float $compaRatio): string
    {
        if ($compaRatio === null) {
            return 'mid';
        }

        return $compaRatio < 0.9 ? 'low' : ($compaRatio > 1.1 ? 'high' : 'mid');
    }

    /**
     * The merit increase in percent for a rating and a compa-ratio.
     *
     * @param  array<string, array<string, float|int|string>>  $matrix
     */
    public static function merit(array $matrix, ?float $rating, ?float $compaRatio): float
    {
        $band = self::ratingBand($rating);

        return $band === null ? 0.0 : (float) ($matrix[$band][self::compaBand($compaRatio)] ?? self::DEFAULT[$band][self::compaBand($compaRatio)]);
    }

    /**
     * The bonus multiplier for a rating.
     *
     * @param  array<string, float|int|string>  $multipliers
     */
    public static function multiplier(array $multipliers, ?float $rating): float
    {
        $band = self::band(self::BONUS_BANDS, $rating) ?? 'none';

        return (float) ($multipliers[$band] ?? self::DEFAULT_MULTIPLIERS[$band]);
    }

    /**
     * A full matrix from what was entered, every cell between 0 and 50.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, array<string, float>>
     */
    public static function clean(array $input): array
    {
        $matrix = [];

        foreach (self::DEFAULT as $band => $cells) {
            foreach ($cells as $column => $default) {
                $value = $input[$band][$column] ?? null;
                $matrix[$band][$column] = is_numeric($value) ? max(0.0, min(50.0, round((float) $value, 2))) : $default;
            }
        }

        return $matrix;
    }

    /** @param  array<string, array{from: float, label: string}>  $bands */
    private static function band(array $bands, ?float $rating): ?string
    {
        if ($rating === null) {
            return null;
        }

        $found = array_key_first($bands);

        foreach ($bands as $key => $band) {
            if ($rating >= $band['from']) {
                $found = $key;
            }
        }

        return $found;
    }
}
