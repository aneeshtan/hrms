<?php

namespace Database\Factories;

use App\Models\HrClockSite;
use App\Models\HrCompany;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrClockSite> */
class HrClockSiteFactory extends Factory
{
    /** Clock-in turned on, 150 metres around a point in Dubai. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'company_id' => HrCompany::factory(),
            'enabled' => true,
            'latitude' => '25.204849',
            'longitude' => '55.270783',
            'radius_m' => 150,
            'anywhere' => false,
        ];
    }
}
