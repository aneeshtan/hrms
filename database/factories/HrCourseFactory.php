<?php

namespace Database\Factories;

use App\Models\HrCourse;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrCourse> */
class HrCourseFactory extends Factory
{
    /** A published optional course for everyone, passed at 80%, with unlimited attempts. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'title' => 'SAMPLE course '.fake()->unique()->numberBetween(1, 99999),
            'summary' => 'SAMPLE summary',
            'estimated_minutes' => 20,
            'mandatory' => false,
            'day_one' => false,
            'any_order' => false,
            'status' => HrCourse::PUBLISHED,
            'pass_mark' => 80,
        ];
    }

    public function draft(): static
    {
        return $this->state(fn (): array => ['status' => HrCourse::DRAFT]);
    }

    public function mandatory(): static
    {
        return $this->state(fn (): array => ['mandatory' => true]);
    }

    public function dayOne(): static
    {
        return $this->state(fn (): array => ['day_one' => true]);
    }
}
