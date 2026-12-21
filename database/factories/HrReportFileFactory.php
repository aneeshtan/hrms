<?php

namespace Database\Factories;

use App\Models\HrReportFile;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<HrReportFile> */
class HrReportFileFactory extends Factory
{
    /** A spreadsheet kept for the usual number of days. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'owner_id' => User::factory(),
            'name' => 'People by company',
            'format' => 'xlsx',
            'path' => 'hr-reports/'.Str::uuid().'.xlsx',
            'rows' => 0,
            'truncated' => false,
            'expires_at' => now()->addDays(HrReportFile::KEEP_DAYS),
        ];
    }

    public function expired(): static
    {
        return $this->state(['expires_at' => now()->subDay()]);
    }
}
