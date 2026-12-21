<?php

namespace App\Http\Resources\Hr;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A person as the HR API gives them: who they are at work and where they sit. Never pay, bank details, private contact
 * details, date of birth, nationality, gender or documents.
 *
 * @property User $resource
 */
final class PersonResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $person = $this->resource;
        $profile = $person->employeeProfile;
        $updated = max($person->updated_at?->getTimestamp() ?? 0, $profile?->updated_at?->getTimestamp() ?? 0);

        return [
            'id' => $person->id,
            'employee_no' => $profile?->employee_no,
            'name' => $person->name,
            'work_email' => $profile?->work_email ?: $person->email,
            'status' => $profile?->left_on !== null ? 'left' : ($person->is_active ? 'active' : 'inactive'),
            'company_id' => $profile?->company_id,
            'department_id' => $person->department_id,
            'manager_id' => $person->reports_to_id,
            'dotted_line_manager_id' => $profile?->dotted_line_id,
            'designation' => $profile?->designation,
            'employment_type' => $profile?->employment_type,
            'grade' => $profile?->grade === null ? null : ['id' => $profile->grade->id, 'code' => $profile->grade->code, 'name' => $profile->grade->name],
            'cost_centre' => $profile?->costCentre === null ? null : ['id' => $profile->costCentre->id, 'code' => $profile->costCentre->code, 'name' => $profile->costCentre->name],
            'joined_on' => $profile?->joined_on?->toDateString(),
            'probation_ends_on' => $profile?->probation_ends_on?->toDateString(),
            'left_on' => $profile?->left_on?->toDateString(),
            'updated_at' => $updated > 0 ? gmdate('Y-m-d\TH:i:s\Z', $updated) : null,
        ];
    }
}
