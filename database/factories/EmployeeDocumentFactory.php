<?php

namespace Database\Factories;

use App\Hr\DocumentKind;
use App\Models\EmployeeDocument;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<EmployeeDocument> */
class EmployeeDocumentFactory extends Factory
{
    /** A sample passport expiring in a year. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'kind' => DocumentKind::Passport,
            'number' => 'SAMPLE'.fake()->unique()->numberBetween(1, 99999),
            'expires_on' => now()->addYear()->toDateString(),
        ];
    }
}
