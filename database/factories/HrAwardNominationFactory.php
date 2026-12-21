<?php

namespace Database\Factories;

use App\Models\HrAwardNomination;
use App\Models\HrAwardWindow;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrAwardNomination> */
class HrAwardNominationFactory extends Factory
{
    /** A nomination HR has not decided yet. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'window_id' => HrAwardWindow::factory(),
            'nominator_id' => User::factory(),
            'nominee_id' => User::factory(),
            'reason' => 'SAMPLE reason',
            'status' => HrAwardNomination::PENDING,
        ];
    }

    public function winner(): static
    {
        return $this->state(['status' => HrAwardNomination::VALIDATED, 'is_winner' => true]);
    }
}
