<?php

namespace Database\Factories;

use App\Models\HrLeaveApprovalStep;
use App\Models\LeaveRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrLeaveApprovalStep> */
class HrLeaveApprovalStepFactory extends Factory
{
    /** The first step of a request, decided by HR. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'leave_request_id' => LeaveRequest::factory(),
            'position' => 1,
            'type' => 'hr',
            'approver_id' => null,
            'status' => HrLeaveApprovalStep::OPEN,
        ];
    }
}
