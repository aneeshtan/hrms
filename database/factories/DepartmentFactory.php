<?php

namespace Database\Factories;

use App\Models\Department;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Department>
 */
class DepartmentFactory extends Factory
{
    /**
     * An active department with a unique name and no head.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Department '.fake()->unique()->numberBetween(1, 99999),
            'head_user_id' => null,
            'sort_order' => 0,
            'archived_at' => null,
        ];
    }

    /** Headed by $head, who is also placed in it. */
    public function headedBy(User $head): static
    {
        return $this->state(fn (): array => ['head_user_id' => $head->id])
            ->afterCreating(function (Department $department) use ($head): void {
                $head->forceFill(['department_id' => $department->id])->save();
            });
    }

    /** Also headed by $head, beside the first head, who is placed in it too. */
    public function secondHeadedBy(User $head): static
    {
        return $this->state(fn (): array => ['second_head_user_id' => $head->id])
            ->afterCreating(function (Department $department) use ($head): void {
                $head->forceFill(['department_id' => $department->id])->save();
            });
    }

    public function archived(): static
    {
        return $this->state(fn (): array => ['archived_at' => now()]);
    }
}
