<?php

namespace Database\Factories;

use App\Models\HrSeparation;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrSeparation> */
class HrSeparationFactory extends Factory
{
    /** A resignation just submitted, with one month's notice. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'kind' => HrSeparation::RESIGNATION,
            'status' => HrSeparation::SUBMITTED,
            'reason_category' => 'other',
            'reason' => 'SAMPLE reason',
            'submitted_on' => '2027-02-02',
            'requested_last_day' => '2027-03-02',
            'notice_months' => 1,
            'earliest_last_day' => '2027-03-02',
        ];
    }

    /** Accepted by HR, with the last working day agreed. */
    public function accepted(string $lastWorkingDay = '2027-03-02'): static
    {
        return $this->state(['status' => HrSeparation::ACCEPTED, 'last_working_day' => $lastWorkingDay, 'decided_at' => now()]);
    }

    /** A termination HR is still preparing. */
    public function termination(): static
    {
        return $this->state([
            'kind' => 'termination',
            'status' => HrSeparation::PREPARING,
            'reason_category' => null,
            'evidence_note' => 'SAMPLE evidence note',
            'requested_last_day' => null,
            'last_working_day' => '2027-03-02',
        ]);
    }
}
