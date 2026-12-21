<?php

namespace App\Http\Controllers\Hr\Api;

use App\Auth\Role;
use App\Hr\LeaveDesk;
use App\Hr\LeaveStatus;
use App\Http\Resources\Hr\LeaveRequestResource;
use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * GET /api/hr/v1/leave-requests and /api/hr/v1/leave-balances (read:leave), for the people the client reaches. A
 * request gives its kind, dates, days and status, never the reason or an attached document. A balance is the year's
 * allowance, what is taken, waiting and left, by kind of leave, as HR Centre counts it.
 */
class LeaveController extends ApiController
{
    public function __construct(private readonly LeaveDesk $desk) {}

    public function requests(Request $request): JsonResponse
    {
        $this->query($request, [
            'status' => ['sometimes', Rule::in(array_map(fn (LeaveStatus $status): string => $status->value, LeaveStatus::cases()))],
            'person_id' => ['sometimes', 'integer', 'min:1'],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $since = $this->updatedSince($request);
        $leave = $this->dataScope($request)->constrainByUser(LeaveRequest::query());

        if ($since !== null) {
            $leave->where('updated_at', '>=', $since);
        }

        if ($request->filled('status')) {
            $leave->where('status', (string) $request->query('status'));
        }

        if ($request->filled('person_id')) {
            $leave->where('user_id', (int) $request->query('person_id'));
        }

        if ($request->filled('from')) {
            $leave->whereDate('ends_on', '>=', (string) $request->query('from'));
        }

        if ($request->filled('to')) {
            $leave->whereDate('starts_on', '<=', (string) $request->query('to'));
        }

        $page = $this->page($request, $leave);

        return response()->json(['data' => LeaveRequestResource::collection($page->getCollection())->resolve($request), 'meta' => $this->meta($page)]);
    }

    public function balances(Request $request): JsonResponse
    {
        $this->query($request, [
            'year' => ['sometimes', 'integer', 'min:2000', 'max:2100'],
            'person_id' => ['sometimes', 'integer', 'min:1'],
        ]);
        $year = (int) $request->query('year', (string) LeaveDesk::today()->year);
        $people = $this->dataScope($request)->constrainUsers(User::query()
            ->where('is_active', true)
            ->where(fn ($query) => $query->whereNull('role')->orWhere('role', '!=', Role::MachineService->value))
            ->with('employeeProfile'));

        if ($request->filled('person_id')) {
            $people->whereKey((int) $request->query('person_id'));
        }

        $page = $this->page($request, $people, 'users.id');
        $data = $page->getCollection()->map(fn (User $person): array => [
            'person_id' => $person->id,
            'employee_no' => $person->employeeProfile?->employee_no,
            'year' => $year,
            'balances' => collect($this->desk->balance($person, $year))->map(fn (array $balance, string $type): array => [
                'type' => $type,
                'label' => $balance['label'],
                'allowance' => $balance['allowance'],
                'taken' => $balance['taken'],
                'waiting' => $balance['waiting'],
                'left' => $balance['left'],
                'available' => $balance['available'],
            ])->values()->all(),
        ])->all();

        return response()->json(['data' => $data, 'meta' => $this->meta($page)]);
    }
}
