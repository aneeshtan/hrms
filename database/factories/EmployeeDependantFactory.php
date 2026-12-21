<?php

namespace Database\Factories;

use App\Models\EmployeeDependant;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<EmployeeDependant> */
class EmployeeDependantFactory extends Factory
{
    /** A spouse who is not the nominee. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => 'SAMPLE Dependant',
            'relation' => 'spouse',
            'is_nominee' => false,
        ];
    }
}
