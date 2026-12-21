<?php

namespace Database\Factories;

use App\Models\HrAppraisal;
use App\Models\HrAppraisalCycle;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrAppraisal> */
class HrAppraisalFactory extends Factory
{
    /** A person's appraisal with goals still being drafted. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'cycle_id' => HrAppraisalCycle::factory(),
            'user_id' => User::factory(),
            'goals_status' => HrAppraisal::GOALS_DRAFT,
        ];
    }
}
