<?php

namespace Database\Factories;

use App\Hr\LeaveRules\CompOff;
use App\Models\HrCompOffCredit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrCompOffCredit> */
class HrCompOffCreditFactory extends Factory
{
    /** One day worked last weekend, waiting for approval. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'worked_on' => now()->previous('Sunday')->toDateString(),
            'days' => 1,
            'reason' => 'SAMPLE weekend work',
            'status' => HrCompOffCredit::PENDING,
            'expires_on' => fn (array $attributes): string => CompOff::expiryFor(CarbonImmutable::parse($attributes['worked_on']))->toDateString(),
        ];
    }

    public function approved(): static
    {
        return $this->state(['status' => HrCompOffCredit::APPROVED, 'decided_at' => now()]);
    }

    public function workedOn(string $date): static
    {
        return $this->state(['worked_on' => $date]);
    }
}
