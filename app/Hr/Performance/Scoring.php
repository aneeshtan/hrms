<?php

namespace App\Hr\Performance;

/**
 * The rating scale and the overall-rating sum. Ratings run from 1 to 5 in steps of one tenth. All sums are done in
 * whole tenths and rounded half up by integer division, so 3.35 becomes 3.4 and never 3.3 the way binary floating
 * point would round it.
 */
final class Scoring
{
    public const SCALE = [
        1 => 'Unsatisfactory',
        2 => 'Needs improvement',
        3 => 'Job done',
        4 => 'Exceeds',
        5 => 'Outstanding',
    ];

    /** A rating at or above this needs an evidence comment. */
    public const EVIDENCE_FROM = 4.0;

    /** A final rating above this needs HR's calibration confirmation before the cycle closes. */
    public const HR_CONFIRM_ABOVE = 4.0;

    /** A final rating at or below this is flagged for an improvement plan. */
    public const PIP_AT_OR_BELOW = 2.0;

    /** Distribution bands for reports: label => [lowest, highest] in tenths. */
    public const BANDS = [
        '0–1.9' => [0, 19],
        '2–2.9' => [20, 29],
        '3–3.9' => [30, 39],
        '4–4.9' => [40, 49],
        '5' => [50, 50],
    ];

    /**
     * Rounds a decimal number half up (away from zero) to the given number of decimals, working on its written digits.
     * A float is first written with ten decimals, which removes binary noise such as 3.3499999999999996.
     */
    public static function roundHalfUp(float|int|string $value, int $decimals = 1): float
    {
        $text = is_string($value) ? trim($value) : sprintf('%.10F', $value);
        $negative = str_starts_with($text, '-');
        $text = ltrim($text, '+-');
        [$whole, $fraction] = array_pad(explode('.', $text, 2), 2, '');
        $whole = ltrim($whole, '0') === '' ? '0' : ltrim($whole, '0');
        $fraction = str_pad($fraction, $decimals + 1, '0');

        $scaled = (int) ($whole.substr($fraction, 0, $decimals));

        if ((int) $fraction[$decimals] >= 5) {
            $scaled++;
        }

        $result = $scaled / (10 ** $decimals);

        return $negative && $scaled !== 0 ? -$result : $result;
    }

    /** A rating as whole tenths: 3.4 becomes 34. */
    public static function tenths(float|int|string $rating): int
    {
        return (int) round(self::roundHalfUp($rating, 1) * 10);
    }

    /**
     * The overall rating: the goals' average weighted by each goal's weight, times the goals' share, plus the plain
     * average of the competencies, times their share, rounded half up to one decimal.
     *
     * @param  list<array{rating: float, weight: int}>  $goals
     * @param  list<float>  $competencies
     */
    public static function overall(array $goals, array $competencies, int $goalWeight, int $competencyWeight): ?float
    {
        $weightTotal = array_sum(array_column($goals, 'weight'));

        if ($goals === [] || $competencies === [] || $weightTotal <= 0) {
            return null;
        }

        $goalSum = 0;

        foreach ($goals as $goal) {
            $goalSum += self::tenths($goal['rating']) * $goal['weight'];
        }

        $competencySum = array_sum(array_map(self::tenths(...), $competencies));
        $count = count($competencies);

        // In tenths: goalSum / weightTotal * goalWeight / 100 + competencySum / count * competencyWeight / 100.
        $numerator = $goalSum * $goalWeight * $count + $competencySum * $competencyWeight * $weightTotal;
        $denominator = $weightTotal * $count * 100;

        return intdiv(2 * $numerator + $denominator, 2 * $denominator) / 10;
    }

    /** The meaning of a rating on the scale, by its whole part. */
    public static function meaning(?float $rating): string
    {
        if ($rating === null) {
            return '';
        }

        return self::SCALE[max(1, min(5, (int) floor($rating + 1e-9)))];
    }

    /** low, mid or high on the 9-box's performance side. */
    public static function performanceBand(float $rating): string
    {
        $tenths = self::tenths($rating);

        return $tenths < 30 ? 'low' : ($tenths < 40 ? 'mid' : 'high');
    }

    /** The report band a rating falls in. */
    public static function band(float $rating): string
    {
        $tenths = self::tenths($rating);

        foreach (self::BANDS as $label => [$from, $to]) {
            if ($tenths >= $from && $tenths <= $to) {
                return $label;
            }
        }

        return array_key_first(self::BANDS);
    }

    /** Whether a rating is on the scale: 1 to 5 in tenths. */
    public static function valid(mixed $rating): bool
    {
        if (! is_numeric($rating)) {
            return false;
        }

        $tenths = (float) $rating * 10;

        return $rating >= 1 && $rating <= 5 && abs($tenths - round($tenths)) < 1e-6;
    }
}
