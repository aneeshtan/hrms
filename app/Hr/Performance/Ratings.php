<?php

namespace App\Hr\Performance;

use App\Models\HrRating;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Each person's final performance rating for a year, as written when an appraisal cycle closes or imported by HR.
 * Pay review and bonus read ratings only through this class.
 */
final class Ratings
{
    public function finalFor(User $person, int $year): ?float
    {
        $rating = HrRating::query()->where('user_id', $person->id)->where('year', $year)->value('rating');

        return $rating === null ? null : (float) $rating;
    }

    /**
     * @return Collection<int, float> Ratings for the year by user id; people without a rating are left out.
     */
    public function forYear(int $year): Collection
    {
        return HrRating::query()
            ->where('year', $year)
            ->whereNotNull('rating')
            ->pluck('rating', 'user_id')
            ->map(fn (mixed $rating): float => (float) $rating);
    }
}
