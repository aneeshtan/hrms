<?php

namespace Database\Factories;

use App\Models\HrApprovalStandIn;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrApprovalStandIn> */
class HrApprovalStandInFactory extends Factory
{
    /** A leave request decided by a delegate. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'subject_type' => 'leave',
            'subject_id' => 1,
            'step' => 'manager',
            'actor_id' => User::factory(),
            'on_behalf_of_id' => User::factory(),
            'via' => HrApprovalStandIn::DELEGATION,
        ];
    }
}
