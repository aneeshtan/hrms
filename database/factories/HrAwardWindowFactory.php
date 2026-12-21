<?php

namespace Database\Factories;

use App\Hr\LeaveDesk;
use App\Models\HrAwardWindow;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrAwardWindow> */
class HrAwardWindowFactory extends Factory
{
    /** A nomination window open today. @return array<string, mixed> */
    public function definition(): array
    {
        $today = LeaveDesk::today();

        return ['name' => 'SAMPLE Spark awards', 'opens_on' => $today->subDays(3), 'closes_on' => $today->addDays(10)];
    }

    public function closed(): static
    {
        $today = LeaveDesk::today();

        return $this->state(['opens_on' => $today->subDays(40), 'closes_on' => $today->subDays(10)]);
    }
}
