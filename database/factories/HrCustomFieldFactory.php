<?php

namespace Database\Factories;

use App\Models\HrCustomField;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrCustomField> */
class HrCustomFieldFactory extends Factory
{
    /** A text field shown on every staff file. @return array<string, mixed> */
    public function definition(): array
    {
        $number = fake()->unique()->numberBetween(1, 99999);

        return [
            'label' => 'SAMPLE field '.$number,
            'key' => 'sample_'.$number,
            'type' => 'text',
            'is_sensitive' => false,
            'is_required' => false,
            'is_active' => true,
            'sort_order' => 0,
        ];
    }

    public function sensitive(): static
    {
        return $this->state(['is_sensitive' => true]);
    }

    public function forCountry(string $country): static
    {
        return $this->state(['country' => strtoupper($country)]);
    }
}
