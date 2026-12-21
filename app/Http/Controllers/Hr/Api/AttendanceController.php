<?php

namespace App\Http\Controllers\Hr\Api;

use App\Hr\Integrations\ApiPunches;
use App\Http\Resources\Hr\AttendanceDayResource;
use App\Models\HrApiPunch;
use App\Models\HrAttendanceDay;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * GET /api/hr/v1/attendance-days (read:attendance): the attendance days of the people the client reaches, for up to
 * MAX_SPAN_DAYS at a time. A scanner ID nobody is linked to belongs to no one and is not sent.
 *
 * POST /api/hr/v1/attendance-punches (write:attendance): clock-in and clock-out punches (App\Hr\Integrations\ApiPunches),
 * up to ApiPunches::MAX_PER_REQUEST at a time. Sending a punch again with the same external_id changes nothing.
 */
class AttendanceController extends ApiController
{
    public const MAX_SPAN_DAYS = 93;

    public function __construct(private readonly ApiPunches $punches) {}

    public function days(Request $request): JsonResponse
    {
        $this->query($request, [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'person_id' => ['sometimes', 'integer', 'min:1'],
        ]);
        $from = CarbonImmutable::parse((string) $request->query('from'));
        $to = CarbonImmutable::parse((string) $request->query('to'));

        if ($from->diffInDays($to) >= self::MAX_SPAN_DAYS) {
            throw ValidationException::withMessages(['to' => 'Ask for at most '.self::MAX_SPAN_DAYS.' days at a time.']);
        }

        $since = $this->updatedSince($request);
        $days = $this->dataScope($request)->constrainByUser(HrAttendanceDay::query()->whereNotNull('user_id'))
            ->whereDate('work_date', '>=', $from->toDateString())
            ->whereDate('work_date', '<=', $to->toDateString());

        if ($since !== null) {
            $days->where('updated_at', '>=', $since);
        }

        if ($request->filled('person_id')) {
            $days->where('user_id', (int) $request->query('person_id'));
        }

        $page = $this->page($request, $days);

        return response()->json(['data' => AttendanceDayResource::collection($page->getCollection())->resolve($request), 'meta' => $this->meta($page)]);
    }

    public function punches(Request $request): JsonResponse
    {
        $input = $request->validate([
            'punches' => ['required', 'array', 'min:1', 'max:'.ApiPunches::MAX_PER_REQUEST],
            'punches.*' => ['required', 'array:external_id,person_id,employee_no,at,direction'],
            'punches.*.external_id' => ['required', 'string', 'min:1', 'max:100', 'regex:/^[A-Za-z0-9._:\-]+$/', 'distinct'],
            'punches.*.person_id' => ['required_without:punches.*.employee_no', 'prohibits:punches.*.employee_no', 'integer', 'min:1'],
            'punches.*.employee_no' => ['required_without:punches.*.person_id', 'string', 'max:20'],
            'punches.*.at' => ['required', 'string', 'max:40', 'date_format:Y-m-d\TH:i:sP,Y-m-d\TH:i:s\Z,Y-m-d\TH:i:s.vP,Y-m-d\TH:i:s.v\Z'],
            'punches.*.direction' => ['required', Rule::in([HrApiPunch::IN, HrApiPunch::OUT])],
        ]);

        $result = $this->punches->record($this->client($request), $this->dataScope($request), array_values($input['punches']));

        return response()->json(['data' => $result]);
    }
}
