<?php

namespace Database\Factories;

use App\Models\HrAppraisalCycle;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrAppraisalCycle> */
class HrAppraisalCycleFactory extends Factory
{
    /** A draft cycle for 2027 with the default weights and competencies. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'year' => 2027,
            'name' => 'SAMPLE appraisal 2027',
            'status' => HrAppraisalCycle::DRAFT,
            'cut_off_on' => '2027-10-01',
            'goal_weight' => 70,
            'competency_weight' => 30,
            'competencies' => HrAppraisalCycle::DEFAULT_COMPETENCIES,
        ];
    }

    public function phase(string $status): static
    {
        return $this->state(fn (): array => ['status' => $status]);
    }
}
