<?php

namespace App\Hr\Rewards;

use App\Models\User;
use Illuminate\Support\Facades\Schema;

/**
 * A person's final performance rating of a year, read from the Performance module when it is installed. Without it
 * nobody has a rating here and HR enters ratings on the review or bonus lines.
 */
final class RatingSource
{
    private const RATINGS = 'App\\Hr\\Performance\\Ratings';

    private ?bool $available = null;

    public function available(): bool
    {
        return $this->available ??= class_exists(self::RATINGS) && Schema::hasTable('hr_ratings');
    }

    public function for(User $person, int $year): ?float
    {
        if (! $this->available()) {
            return null;
        }

        $rating = app(self::RATINGS)->finalFor($person, $year);

        return $rating === null ? null : (float) $rating;
    }
}
