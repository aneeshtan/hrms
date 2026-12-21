<?php

namespace Database\Factories;

use App\Models\HrAsset;
use App\Models\HrCompany;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrAsset> */
class HrAssetFactory extends Factory
{
    /** A laptop in stock in a new company. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'company_id' => HrCompany::factory(),
            'kind' => 'Laptop',
            'tag' => 'SAMPLE-'.fake()->unique()->numberBetween(1000, 999999),
            'description' => 'SAMPLE laptop',
            'status' => HrAsset::IN_STOCK,
        ];
    }

    public function in(HrCompany $company): static
    {
        return $this->state(['company_id' => $company->id]);
    }
}
