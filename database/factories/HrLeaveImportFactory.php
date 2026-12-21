<?php

namespace Database\Factories;

use App\Models\HrLeaveImport;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrLeaveImport> */
class HrLeaveImportFactory extends Factory
{
    /** @return array<string, mixed> An import of two requests for one person. */
    public function definition(): array
    {
        return [
            'imported_by' => User::factory(),
            'requests' => 2,
            'people' => 1,
            'days' => 3,
            'file_name' => 'past-leave.csv',
        ];
    }
}
