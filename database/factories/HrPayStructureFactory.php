<?php

namespace Database\Factories;

use App\Models\HrPayStructure;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrPayStructure> */
class HrPayStructureFactory extends Factory
{
    /** No extra components from the start of 2026. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'effective_on' => '2026-01-01',
            'currency' => 'USD',
            'lines' => json_encode(['amounts' => [], 'off' => []]),
        ];
    }
}
