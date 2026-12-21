<?php

namespace Database\Factories;

use App\Models\HrJobDescription;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrJobDescription> */
class HrJobDescriptionFactory extends Factory
{
    /** A job description with no scores yet. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'title' => 'SAMPLE job '.fake()->unique()->numberBetween(1, 99999),
            'body' => 'SAMPLE duties',
            'scores' => [],
            'points' => 0,
        ];
    }
}
