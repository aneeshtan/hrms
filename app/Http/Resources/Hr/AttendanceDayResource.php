<?php

namespace App\Http\Resources\Hr;

use App\Models\HrAttendanceDay;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One person's attendance day as the HR API gives it: In and Out in the time of their company, minutes worked, and the
 * overtime their manager approved. Times are HH:MM:SS.
 *
 * @property HrAttendanceDay $resource
 */
final class AttendanceDayResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $day = $this->resource;

        return [
            'id' => $day->id,
            'person_id' => $day->user_id,
            'work_date' => $day->work_date->toDateString(),
            'first_in' => $day->first_in,
            'last_out' => $day->last_out,
            'regular_minutes' => $day->regular_minutes,
            'overtime_minutes' => $day->overtime_minutes,
            'overtime_approved_minutes' => $day->overtime_approved_minutes,
            'total_minutes' => $day->total_minutes,
            'source' => $day->source,
            'updated_at' => $day->updated_at?->utc()->toIso8601ZuluString(),
        ];
    }
}
