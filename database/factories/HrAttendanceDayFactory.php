<?php

namespace Database\Factories;

use App\Models\HrAttendanceDay;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrAttendanceDay> */
class HrAttendanceDayFactory extends Factory
{
    /** A full day at the office for a scanner ID nobody is linked to yet. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => null,
            'scanner_user_id' => (string) fake()->unique()->numberBetween(1, 99999),
            'work_date' => now()->subDay()->toDateString(),
            'first_in' => '08:55:00',
            'last_out' => '18:05:00',
            'regular_minutes' => 540,
            'overtime_minutes' => 0,
            'total_minutes' => 550,
            'scanner_exceptions' => null,
            'scanner_leave' => null,
            'source' => 'upload',
            'imported_at' => now(),
        ];
    }

    /** The scanner saw nobody that day. */
    public function absent(): static
    {
        return $this->state(['first_in' => null, 'last_out' => null, 'regular_minutes' => 0, 'total_minutes' => 0, 'scanner_exceptions' => 'Absence']);
    }
}
