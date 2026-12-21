<?php

namespace Database\Factories;

use App\Models\HrApprovalEscalation;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrApprovalEscalation> */
class HrApprovalEscalationFactory extends Factory
{
    /** A leave request whose approver was reminded. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'subject_type' => 'leave',
            'subject_id' => 1,
            'step' => 'manager',
            'reminded_at' => now(),
        ];
    }
}
