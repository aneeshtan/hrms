<?php

namespace App\Http\Resources\Hr;

use App\Models\LeaveRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A leave request as the HR API gives it: the kind, the dates, the days and where it stands. Never the reason given,
 * the decision note or an attached document, which can be medical.
 *
 * @property LeaveRequest $resource
 */
final class LeaveRequestResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $leave = $this->resource;

        return [
            'id' => $leave->id,
            'person_id' => $leave->user_id,
            'type' => $leave->type->value,
            'type_label' => $leave->type->label(),
            'starts_on' => $leave->starts_on->toDateString(),
            'ends_on' => $leave->ends_on->toDateString(),
            'half_day' => (bool) $leave->half_day,
            'days' => (float) $leave->days,
            'status' => $leave->status->value,
            'decided_at' => $leave->decided_at?->utc()->toIso8601ZuluString(),
            'created_at' => $leave->created_at?->utc()->toIso8601ZuluString(),
            'updated_at' => $leave->updated_at?->utc()->toIso8601ZuluString(),
        ];
    }
}
