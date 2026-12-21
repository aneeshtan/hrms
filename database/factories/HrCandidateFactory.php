<?php

namespace Database\Factories;

use App\Models\HrCandidate;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrCandidate> */
class HrCandidateFactory extends Factory
{
    /** A candidate who applied directly. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => 'SAMPLE Candidate '.fake()->unique()->numberBetween(1, 99999),
            'email' => 'sample.candidate'.fake()->unique()->numberBetween(1, 99999).'@example.test',
            'phone' => '+971 50 000 0000',
            'source' => 'direct',
        ];
    }
}
