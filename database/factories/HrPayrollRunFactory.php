<?php

namespace Database\Factories;

use App\Models\HrCompany;
use App\Models\HrPayrollRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrPayrollRun> */
class HrPayrollRunFactory extends Factory
{
    /** @return array<string, mixed> An empty draft run for March 2027. */
    public function definition(): array
    {
        return [
            'company_id' => HrCompany::factory(),
            'year' => 2027,
            'month' => 3,
            'status' => HrPayrollRun::DRAFT,
        ];
    }
}
