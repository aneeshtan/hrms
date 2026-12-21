<?php

namespace Database\Factories;

use App\Models\EmployeeMovement;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<EmployeeMovement> */
class EmployeeMovementFactory extends Factory
{
    /** A role change waiting for approval. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'kind' => 'role_change',
            'effective_on' => '2027-01-01',
            'changes' => ['designation' => ['from' => null, 'to' => 'SAMPLE designation']],
            'reason' => 'SAMPLE reason',
            'status' => EmployeeMovement::PENDING,
        ];
    }

    /**
     * Already applied to the staff file.
     *
     * @param  array<string, array{from: mixed, to: mixed}>  $changes
     */
    public function applied(array $changes, string $effectiveOn): static
    {
        return $this->state(['status' => EmployeeMovement::APPLIED, 'changes' => $changes, 'effective_on' => $effectiveOn, 'applied_at' => $effectiveOn.' 08:00:00']);
    }
}
