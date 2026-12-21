<?php

namespace Database\Factories;

use App\Hr\ChecklistKind;
use App\Models\EmployeeTask;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<EmployeeTask> */
class EmployeeTaskFactory extends Factory
{
    /** An open onboarding step owned by HR. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'kind' => ChecklistKind::Onboarding,
            'title' => 'SAMPLE step '.fake()->unique()->numberBetween(1, 99999),
            'assignee_id' => null,
            'due_on' => now()->addWeek()->toDateString(),
        ];
    }
}
