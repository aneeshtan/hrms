<?php

namespace Database\Factories;

use App\Models\HrApplication;
use App\Models\HrCandidate;
use App\Models\HrRequisition;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrApplication> */
class HrApplicationFactory extends Factory
{
    /** A new application to an approved requisition. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'candidate_id' => HrCandidate::factory(),
            'requisition_id' => HrRequisition::factory()->approved(),
            'stage' => 'new',
        ];
    }
}
