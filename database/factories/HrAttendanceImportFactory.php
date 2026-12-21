<?php

namespace Database\Factories;

use App\Models\HrAttendanceImport;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HrAttendanceImport> */
class HrAttendanceImportFactory extends Factory
{
    /** An uploaded scanner file with nothing rejected. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'source' => HrAttendanceImport::UPLOAD,
            'file_name' => 'SAMPLE-daily.csv',
            'rows_read' => 1,
            'rows_created' => 1,
            'error_report' => ['errors' => [], 'unmatched' => []],
        ];
    }
}
