<?php

namespace Database\Factories;

use App\Models\HrApprovalDelegation;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrApprovalDelegation> */
class HrApprovalDelegationFactory extends Factory
{
    /** A week from today. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'delegator_id' => User::factory(),
            'delegate_id' => User::factory(),
            'starts_on' => now()->toDateString(),
            'ends_on' => now()->addDays(6)->toDateString(),
            'note' => 'SAMPLE annual leave',
        ];
    }

    public function from(User $delegator): static
    {
        return $this->state(['delegator_id' => $delegator->id, 'created_by' => $delegator->id]);
    }

    public function to(User $delegate): static
    {
        return $this->state(['delegate_id' => $delegate->id]);
    }

    public function between(string $from, string $to): static
    {
        return $this->state(['starts_on' => $from, 'ends_on' => $to]);
    }
}
