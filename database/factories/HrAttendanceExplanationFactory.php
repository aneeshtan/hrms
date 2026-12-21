<?php

namespace Database\Factories;

use App\Models\HrAttendanceExplanation;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrAttendanceExplanation> */
class HrAttendanceExplanationFactory extends Factory
{
    /** A missing punch-out explained yesterday, waiting for a decision. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'work_date' => now()->subDay()->toDateString(),
            'original_status' => 'missing_out',
            'reason' => 'SAMPLE reason',
            'corrected_out' => '18:00:00',
            'status' => HrAttendanceExplanation::PENDING,
        ];
    }
}
