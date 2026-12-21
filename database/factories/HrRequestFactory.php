<?php

namespace Database\Factories;

use App\Models\HrRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrRequest> */
class HrRequestFactory extends Factory
{
    /** An open payroll question for HR, raised now with the default targets. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'category' => 'payroll_question',
            'category_label' => 'Payroll question',
            'queue' => HrRequest::QUEUE_HR,
            'confidential' => false,
            'subject' => 'SAMPLE request',
            'details' => 'SAMPLE details',
            'status' => HrRequest::OPEN,
            'response_hours' => 8,
            'resolution_days' => 3,
            'first_response_due_at' => now()->addDay(),
            'resolution_due_at' => now()->addDays(5),
        ];
    }
}
