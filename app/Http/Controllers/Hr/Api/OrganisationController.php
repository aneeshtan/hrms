<?php

namespace App\Http\Controllers\Hr\Api;

use App\Models\Department;
use App\Models\HrCompany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/hr/v1/organisation (read:organisation): the countries, companies and branches the client reaches, and the
 * group's departments (they are shared by every company).
 */
class OrganisationController extends ApiController
{
    public function show(Request $request): JsonResponse
    {
        $scope = $this->dataScope($request);
        $companies = HrCompany::query()->orderBy('name')->orderBy('id')
            ->get(['id', 'name', 'kind', 'parent_id', 'country', 'city', 'currency', 'timezone', 'is_active', 'updated_at'])
            ->filter(fn (HrCompany $company): bool => $scope->coversCompany($company->id))
            ->values();
        $present = fn (HrCompany $company): array => [
            'id' => $company->id,
            'name' => $company->name,
            'parent_id' => $company->parent_id,
            'country' => $company->country,
            'city' => $company->city,
            'currency' => $company->currency,
            'timezone' => $company->timezone,
            'active' => (bool) $company->is_active,
            'updated_at' => $company->updated_at?->utc()->toIso8601ZuluString(),
        ];

        return response()->json(['data' => [
            'countries' => $companies->pluck('country')->unique()->sort()->values()->all(),
            'companies' => $companies->where('kind', 'company')->map($present)->values()->all(),
            'branches' => $companies->where('kind', 'branch')->map($present)->values()->all(),
            'departments' => $scope->isEmpty() ? [] : Department::query()->active()->orderBy('name')->get(['id', 'name', 'updated_at'])
                ->map(fn (Department $department): array => ['id' => $department->id, 'name' => $department->name])->all(),
        ]]);
    }
}
