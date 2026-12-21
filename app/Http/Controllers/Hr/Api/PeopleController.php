<?php

namespace App\Http\Controllers\Hr\Api;

use App\Auth\Role;
use App\Http\Resources\Hr\PersonResource;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/hr/v1/people and /api/hr/v1/people/{id} (read:people): the people the client reaches, leavers included,
 * machine accounts never. updated_since takes a change to the account or the employee file. A person outside the
 * client's data limit answers 404, exactly as one who does not exist. No pay is ever sent here.
 */
class PeopleController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $this->query($request, ['status' => ['sometimes', 'in:active,left,all']]);
        $since = $this->updatedSince($request);
        $people = $this->people($request);

        if ($since !== null) {
            $people->where(fn ($query) => $query->where('users.updated_at', '>=', $since)
                ->orWhereHas('employeeProfile', fn ($profile) => $profile->where('updated_at', '>=', $since)));
        }

        match ($request->query('status', 'all')) {
            'active' => $people->where('is_active', true)->whereDoesntHave('employeeProfile', fn ($profile) => $profile->whereNotNull('left_on')),
            'left' => $people->whereHas('employeeProfile', fn ($profile) => $profile->whereNotNull('left_on')),
            default => null,
        };

        $page = $this->page($request, $people, 'users.id');

        return response()->json(['data' => PersonResource::collection($page->getCollection())->resolve($request), 'meta' => $this->meta($page)]);
    }

    public function show(Request $request, int $person): JsonResponse
    {
        $found = $this->people($request)->whereKey($person)->first();
        abort_unless($found instanceof User, 404);

        return response()->json(['data' => (new PersonResource($found))->resolve($request)]);
    }

    /** @return Builder<User> */
    private function people(Request $request): Builder
    {
        $query = User::query()
            ->where(fn ($people) => $people->whereNull('role')->orWhere('role', '!=', Role::MachineService->value))
            ->with(['employeeProfile.grade:id,code,name', 'employeeProfile.costCentre:id,code,name']);

        return $this->dataScope($request)->constrainUsers($query);
    }
}
