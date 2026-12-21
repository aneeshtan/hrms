<?php

namespace Database\Factories;

use App\Models\HrRating;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrRating> */
class HrRatingFactory extends Factory
{
    /** An imported rating of 3.0 for 2026. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'year' => 2026,
            'rating' => 3.0,
            'source' => HrRating::IMPORTED,
        ];
    }
}
