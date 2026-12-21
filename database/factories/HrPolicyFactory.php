<?php

namespace Database\Factories;

use App\Models\HrPolicy;
use App\Models\HrPolicyVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrPolicy> */
class HrPolicyFactory extends Factory
{
    /** A policy for everyone that needs a signature, with one version in force. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'title' => 'SAMPLE policy '.fake()->unique()->numberBetween(1, 99999),
            'summary' => 'SAMPLE summary',
            'category' => 'policy',
            'important' => false,
            'requires_signature' => true,
            'resign_yearly' => false,
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (HrPolicy $policy): void {
            if ($policy->current_version_id === null) {
                $version = HrPolicyVersion::factory()->create(['hr_policy_id' => $policy->id]);
                $policy->update(['current_version_id' => $version->id]);
            }
        });
    }

    public function important(): static
    {
        return $this->state(fn (): array => ['important' => true]);
    }

    public function resignYearly(): static
    {
        return $this->state(fn (): array => ['resign_yearly' => true]);
    }

    public function readOnly(): static
    {
        return $this->state(fn (): array => ['requires_signature' => false]);
    }
}
