<?php

namespace Database\Factories;

use App\Models\EmployeePay;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<EmployeePay> */
class EmployeePayFactory extends Factory
{
    /** Pay of 3,000 basic and 1,000 housing a month from the start of 2026. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'effective_on' => '2026-01-01',
            'currency' => 'USD',
            'basic' => '3000.00',
            'housing' => '1000.00',
            'transport' => '0.00',
            'other' => '0.00',
        ];
    }
}
