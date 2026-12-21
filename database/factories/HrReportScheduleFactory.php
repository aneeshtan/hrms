<?php

namespace Database\Factories;

use App\Models\HrReportSchedule;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrReportSchedule> */
class HrReportScheduleFactory extends Factory
{
    /** A monthly headcount report with nobody to tell yet. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'report_key' => 'monthly_headcount',
            'frequency' => 'monthly',
            'recipient_ids' => [],
        ];
    }

    public function weekly(): static
    {
        return $this->state(['frequency' => 'weekly']);
    }
}
