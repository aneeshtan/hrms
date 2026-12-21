<?php

namespace Database\Factories;

use App\Models\HrRequisition;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrRequisition> */
class HrRequisitionFactory extends Factory
{
    /** A draft requisition for one new person. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'title' => 'SAMPLE Sales executive',
            'reason' => 'new',
            'headcount' => 1,
            'employment_type' => 'employee',
            'requested_by' => User::factory(),
            'hiring_manager_id' => fn (array $attributes): int => (int) $attributes['requested_by'],
            'status' => HrRequisition::DRAFT,
        ];
    }

    /** Approved and open for candidates. */
    public function approved(): static
    {
        return $this->state(['status' => HrRequisition::APPROVED, 'decided_at' => now()]);
    }
}
