<?php

namespace App\Hr\World;

use App\Auth\Role;
use App\Hr\HrAccess;
use App\Hr\LeaveDesk;
use App\Hr\LeaveStatus;
use App\Hr\WorkingCalendar;
use App\Models\Department;
use App\Models\EmployeeProfile;
use App\Models\HrCompany;
use App\Models\HrTravelRequest;
use App\Models\LeaveRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The world map of the whole group's people, for HR of the whole group only. A person is placed at the city of the
 * company or branch on their employee file: the map shows where people are based, never where a person is. Approved
 * leave and approved or booked trips say who is away today, and a trip draws a route to its city.
 *
 * Everyone on staff today is counted; someone with no company on their file cannot be placed and is counted apart.
 */
final class WorldMap
{
    /** What a person is doing today, as the map words it. */
    public const TODAY = ['base' => 'At base', 'leave' => 'On leave', 'travel' => 'Travelling'];

    public function __construct(
        private readonly HrAccess $access,
        private readonly Gazetteer $gazetteer,
    ) {}

    /** HR for the whole group and administrators: the map shows every country at once. */
    public function canOpen(User $actor): bool
    {
        return $this->access->managesGroup($actor);
    }

    /**
     * @return array{
     *     as_of: string,
     *     today: string,
     *     sites: list<array{key: string, country: string, country_name: string, city: string, lat: float, lng: float, exact: bool, timezone: string, companies: list<int>}>,
     *     companies: list<array{id: int, name: string, kind: string, country: string, parent_id: int|null}>,
     *     departments: list<array{id: int, name: string}>,
     *     people: list<array<string, mixed>>,
     *     unplaced: int,
     * }
     */
    public function snapshot(): array
    {
        $today = LeaveDesk::today()->toDateString();
        $companies = HrCompany::query()->orderBy('name')->get(['id', 'name', 'kind', 'parent_id', 'country', 'city', 'timezone'])->keyBy('id');

        $sites = [];
        $siteOfCompany = [];

        foreach ($companies as $company) {
            $spot = $this->gazetteer->locate($company->country, $company->city);

            if ($spot === null) {
                continue;
            }

            $key = $company->country.':'.$spot['place'];
            $sites[$key] ??= [
                'key' => $key,
                'country' => $company->country,
                'country_name' => $spot['country_name'],
                'city' => $spot['place'],
                'lat' => $spot['lat'],
                'lng' => $spot['lng'],
                'exact' => $spot['exact'],
                'timezone' => $company->timezone ?: WorkingCalendar::TIMEZONE,
                'companies' => [],
            ];
            $sites[$key]['companies'][] = $company->id;
            $siteOfCompany[$company->id] = $key;
        }

        $leave = LeaveRequest::query()->where('status', LeaveStatus::Approved->value)
            ->whereDate('starts_on', '<=', $today)->whereDate('ends_on', '>=', $today)
            ->toBase()->get(['user_id', 'ends_on'])->keyBy('user_id');

        $trips = HrTravelRequest::query()
            ->whereIn('status', [HrTravelRequest::APPROVED, HrTravelRequest::BOOKED, HrTravelRequest::COMPLETED])
            ->whereDate('starts_on', '<=', $today)->whereDate('ends_on', '>=', $today)
            ->toBase()->get(['user_id', 'city', 'country', 'ends_on'])->keyBy('user_id');

        $staff = User::query()
            ->where('is_active', true)
            ->where(fn (Builder $people) => $people->whereNull('role')->orWhere('role', '!=', Role::MachineService->value))
            ->with('employeeProfile:id,user_id,company_id,designation,employment_type,gender,nationality,joined_on')
            ->orderBy('name')
            ->get(['id', 'name', 'department_id']);

        $people = [];
        $unplaced = 0;
        $usedSites = [];

        foreach ($staff as $person) {
            $file = $person->employeeProfile;
            $siteKey = $siteOfCompany[$file?->company_id] ?? null;

            if ($siteKey === null) {
                $unplaced++;

                continue;
            }

            $usedSites[$siteKey] = true;
            $row = [
                'id' => $person->id,
                'name' => $person->name,
                'title' => $file->designation,
                'site' => $siteKey,
                'company_id' => $file->company_id,
                'department_id' => $person->department_id,
                'type' => $file->employment_type ?: 'employee',
                'gender' => $file->gender,
                'nationality' => $file->nationality,
                'joined_on' => $file->joined_on?->toDateString(),
                'today' => 'base',
            ];

            if (($trip = $trips->get($person->id)) !== null) {
                $spot = $this->gazetteer->locate($trip->country, $trip->city);
                $row['today'] = 'travel';
                $row['until'] = CarbonImmutable::parse($trip->ends_on)->toDateString();
                $row['trip'] = [
                    'city' => $trip->city,
                    'country' => $trip->country,
                    'country_name' => $spot['country_name'] ?? $trip->country,
                    'lat' => $spot['lat'] ?? null,
                    'lng' => $spot['lng'] ?? null,
                ];
            } elseif (($away = $leave->get($person->id)) !== null) {
                $row['today'] = 'leave';
                $row['until'] = CarbonImmutable::parse($away->ends_on)->toDateString();
            }

            $people[] = $row;
        }

        $usedCompanies = array_flip(array_column($people, 'company_id'));
        $usedDepartments = array_filter(array_unique(array_column($people, 'department_id')));

        return [
            'as_of' => CarbonImmutable::now('UTC')->toIso8601String(),
            'today' => $today,
            'sites' => array_values(array_intersect_key($sites, $usedSites)),
            'companies' => $companies->filter(fn (HrCompany $company): bool => isset($usedCompanies[$company->id]))
                ->map(fn (HrCompany $company): array => [
                    'id' => $company->id, 'name' => $company->name, 'kind' => $company->kind,
                    'country' => $company->country, 'parent_id' => $company->parent_id,
                ])->values()->all(),
            'departments' => Department::query()->whereIn('id', $usedDepartments)->orderBy('name')->get(['id', 'name'])
                ->map(fn (Department $department): array => ['id' => $department->id, 'name' => $department->name])->all(),
            'people' => $people,
            'unplaced' => $unplaced,
        ];
    }

    /**
     * The words the page's filters show, so the list and the picture read the same.
     *
     * @return array{types: array<string, string>, genders: array<string, string>, today: array<string, string>}
     */
    public static function labels(): array
    {
        return ['types' => EmployeeProfile::EMPLOYMENT_TYPES, 'genders' => EmployeeProfile::GENDERS, 'today' => self::TODAY];
    }
}
