<?php

namespace Database\Factories;

use App\Models\EmployeeChangeRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<EmployeeChangeRequest> */
class EmployeeChangeRequestFactory extends Factory
{
    /** A request to change bank details, waiting for HR. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'kind' => 'bank',
            'proposal' => json_encode(['bank_name' => 'SAMPLE Bank', 'bank_account' => 'SAMPLE-0001']),
            'status' => EmployeeChangeRequest::PENDING,
        ];
    }
}
