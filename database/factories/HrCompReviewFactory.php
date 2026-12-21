<?php

namespace Database\Factories;

use App\Hr\Rewards\MeritMatrix;
use App\Models\HrCompReview;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrCompReview> */
class HrCompReviewFactory extends Factory
{
    /** An open review of 2027 on gross pay with the default merit matrix and nothing else added. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'year' => 2027,
            'name' => 'SAMPLE review 2027',
            'effective_on' => '2027-04-01',
            'basis' => 'gross',
            'inflation_pct' => 0,
            'merit_matrix' => MeritMatrix::DEFAULT,
            'promotion_pct' => 0,
            'budget_pct' => 5,
            'manager_points' => 2,
            'status' => HrCompReview::OPEN,
        ];
    }
}
