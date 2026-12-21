<?php

namespace Database\Factories;

use App\Models\HrPolicy;
use App\Models\HrPolicyVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrPolicyVersion> */
class HrPolicyVersionFactory extends Factory
{
    /** A first version with no PDF attached. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'hr_policy_id' => HrPolicy::factory(),
            'version_label' => '1.0',
            'effective_on' => '2026-01-01',
        ];
    }
}
