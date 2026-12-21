<?php

namespace App\Http\Requests;

use App\Hr\Office\OfficeSites;
use App\Models\HrCompany;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * Changes to one company's or branch's floor plan on the Live office page, made by HR who look after that site or an
 * administrator. Only people placed in that very unit
 * can be put on one of its seats.
 */
class SaveSiteOfficeLayoutRequest extends SaveOfficeLayoutRequest
{
    public function authorize(): bool
    {
        $site = $this->site() ?? abort(404);

        return $this->user() !== null && app(OfficeSites::class)->canEdit($this->user(), $site);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $siteId = (int) $this->route('company');

        return [
            ...parent::rules(),
            'ops.*.item.user_id' => [
                'nullable', 'integer',
                Rule::exists('users', 'id')->where('is_active', true),
                Rule::exists('employee_profiles', 'user_id')->where('company_id', $siteId),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...parent::messages(),
            'ops.*.item.user_id.exists' => 'That person is not active at this site.',
        ];
    }

    /** The company or branch named in the address; it exists or the request is refused. */
    public function site(): ?HrCompany
    {
        return HrCompany::query()->find((int) $this->route('company'));
    }
}
