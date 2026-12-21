<?php

namespace App\Http\Resources\Hr;

use App\Models\HrPayrollRun;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A checked payroll run as the HR API lists it: whose and which month, and where it stands. No amounts.
 *
 * @property HrPayrollRun $resource
 */
final class PayrollRunResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $run = $this->resource;

        return [
            'id' => $run->id,
            'company_id' => $run->company_id,
            'includes_branches' => (bool) $run->include_branches,
            'year' => $run->year,
            'month' => $run->month,
            'status' => $run->status,
            'checked_at' => $run->checked_at?->utc()->toIso8601ZuluString(),
            'updated_at' => $run->updated_at?->utc()->toIso8601ZuluString(),
        ];
    }
}
