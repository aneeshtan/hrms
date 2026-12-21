<?php

namespace Database\Factories;

use App\Models\HrThanks;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrThanks> */
class HrThanksFactory extends Factory
{
    /** A thank-you between two people. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'from_user_id' => User::factory(),
            'to_user_id' => User::factory(),
            'value' => 'Teamwork',
            'message' => 'SAMPLE thank you for the help',
        ];
    }
}
