<?php

namespace App\Http\Requests;

use App\Team\OfficeFloor;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Changes to an office floor plan: each operation puts one room, piece of furniture or seat in place, or takes one
 * away. SaveSiteOfficeLayoutRequest decides who may change which site's plan.
 */
abstract class SaveOfficeLayoutRequest extends FormRequest
{
    abstract public function authorize(): bool;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'ops' => ['required', 'array', 'min:1', 'max:100'],
            'ops.*.op' => ['required', Rule::in(['upsert', 'remove'])],
            'ops.*.id' => ['required', 'string', 'regex:/^[a-z0-9-]{4,32}$/'],
            'ops.*.item' => ['required_if:ops.*.op,upsert', 'array'],
            'ops.*.item.type' => ['required_with:ops.*.item', Rule::in(OfficeFloor::TYPES)],
            'ops.*.item.x' => ['required_with:ops.*.item', 'integer', 'between:0,'.OfficeFloor::WIDTH],
            'ops.*.item.y' => ['required_with:ops.*.item', 'integer', 'between:0,'.OfficeFloor::HEIGHT],
            'ops.*.item.w' => ['nullable', 'integer', 'between:20,'.OfficeFloor::WIDTH],
            'ops.*.item.h' => ['nullable', 'integer', 'between:20,'.OfficeFloor::HEIGHT],
            'ops.*.item.r' => ['nullable', Rule::in([0, 90, 180, 270])],
            'ops.*.item.label' => ['nullable', 'string', 'max:60'],
            'ops.*.item.kind' => ['nullable', Rule::in([...OfficeFloor::ROOM_KINDS, ...OfficeFloor::FIXTURE_KINDS])],
            'ops.*.item.user_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'ops.*.item.person' => ['nullable', 'string', 'max:80'],
            'ops.*.item.department_id' => ['nullable', 'integer', Rule::exists('departments', 'id')->whereNull('archived_at')],
            'ops.*.item.department' => ['nullable', 'string', 'max:80'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'ops.*.item.user_id.exists' => 'That person is no longer active on the team.',
            'ops.*.item.department_id.exists' => 'That department no longer exists.',
        ];
    }

    /**
     * @return list<array{op: string, id: string, item?: array<string, mixed>}>
     */
    public function operations(): array
    {
        return array_values($this->validated('ops'));
    }
}
