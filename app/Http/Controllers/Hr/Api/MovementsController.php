<?php

namespace App\Http\Controllers\Hr\Api;

use App\Hr\Access\Scope;
use App\Models\EmployeeMovement;
use App\Models\EmployeeProfile;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * GET /api/hr/v1/movements (read:movements): who joined, who left, and every transfer, promotion or other movement
 * that took effect between two dates (at most MAX_SPAN_DAYS apart), by effective date. A movement is sent when the
 * client reaches the person's company now or either side of a company transfer. Only the fields in FIELDS are sent
 * with their old and new value: never pay, or a reason for leaving.
 */
class MovementsController extends ApiController
{
    public const MAX_SPAN_DAYS = 366;

    /** The changes of a movement that are sent. */
    public const FIELDS = [
        'company_id', 'grade_id', 'cost_centre_id', 'designation', 'employment_type', 'department_id', 'reports_to_id',
        'dotted_line_id', 'joined_on', 'left_on', 'employee_no',
    ];

    public function index(Request $request): JsonResponse
    {
        $this->query($request, [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'type' => ['sometimes', 'in:joiner,leaver,movement'],
        ]);
        $from = CarbonImmutable::parse((string) $request->query('from'))->toDateString();
        $to = CarbonImmutable::parse((string) $request->query('to'))->toDateString();

        if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) >= self::MAX_SPAN_DAYS) {
            throw ValidationException::withMessages(['to' => 'Ask for at most '.self::MAX_SPAN_DAYS.' days at a time.']);
        }

        $scope = $this->dataScope($request);
        $since = $this->updatedSince($request);
        $type = $request->query('type');
        $items = collect();

        if ($type === null || $type === 'joiner') {
            $items = $items->merge($this->files($scope, 'joined_on', $from, $to, $since)->map(fn (EmployeeProfile $profile): array => [
                'type' => 'joiner', 'id' => 'joiner-'.$profile->user_id, 'person_id' => $profile->user_id, 'effective_on' => $profile->joined_on?->toDateString(),
                'company_id' => $profile->company_id, 'changes' => (object) [],
            ]));
        }

        if ($type === null || $type === 'leaver') {
            $items = $items->merge($this->files($scope, 'left_on', $from, $to, $since)->map(fn (EmployeeProfile $profile): array => [
                'type' => 'leaver', 'id' => 'leaver-'.$profile->user_id, 'person_id' => $profile->user_id, 'effective_on' => $profile->left_on?->toDateString(),
                'company_id' => $profile->company_id, 'changes' => (object) [],
            ]));
        }

        if ($type === null || $type === 'movement') {
            $items = $items->merge($this->movements($scope, $from, $to, $since));
        }

        $sorted = $items->sortBy(fn (array $item): string => $item['effective_on'].'|'.$item['id'])->values();
        $perPage = $this->perPage($request);
        $current = max(1, (int) $request->query('page', 1));
        $page = new LengthAwarePaginator($sorted->forPage($current, $perPage)->values(), $sorted->count(), $perPage, $current);

        return response()->json(['data' => $page->getCollection()->all(), 'meta' => $this->meta($page)]);
    }

    /** @return Collection<int, EmployeeProfile> */
    private function files(Scope $scope, string $dateColumn, string $from, string $to, ?CarbonImmutable $since): Collection
    {
        $query = $scope->constrainByUser(EmployeeProfile::query())
            ->whereDate($dateColumn, '>=', $from)
            ->whereDate($dateColumn, '<=', $to);

        if ($since !== null) {
            $query->where('updated_at', '>=', $since);
        }

        return $query->get(['user_id', 'company_id', 'joined_on', 'left_on']);
    }

    /** @return Collection<int, array<string, mixed>> */
    private function movements(Scope $scope, string $from, string $to, ?CarbonImmutable $since): Collection
    {
        $query = EmployeeMovement::query()->where('status', EmployeeMovement::APPLIED)
            ->whereDate('effective_on', '>=', $from)
            ->whereDate('effective_on', '<=', $to);

        if ($since !== null) {
            $query->where('updated_at', '>=', $since);
        }

        $movements = $query->get(['id', 'user_id', 'kind', 'effective_on', 'changes', 'applied_at']);
        $current = EmployeeProfile::query()->whereIn('user_id', $movements->pluck('user_id')->unique())->pluck('company_id', 'user_id');

        return $movements->filter(function (EmployeeMovement $movement) use ($scope, $current): bool {
            $companies = [$current->get($movement->user_id), $movement->changes['company_id']['from'] ?? null, $movement->changes['company_id']['to'] ?? null];

            foreach ($companies as $companyId) {
                if (is_numeric($companyId) && $scope->coversCompany((int) $companyId)) {
                    return true;
                }
            }

            return $scope->isAll();
        })->map(fn (EmployeeMovement $movement): array => [
            'type' => $movement->kind,
            'id' => 'movement-'.$movement->id,
            'person_id' => $movement->user_id,
            'effective_on' => $movement->effective_on->toDateString(),
            'company_id' => $current->get($movement->user_id) === null ? null : (int) $current->get($movement->user_id),
            'changes' => (object) collect($movement->changes ?? [])->only(self::FIELDS)
                ->map(fn (mixed $change): array => ['from' => is_array($change) ? ($change['from'] ?? null) : null, 'to' => is_array($change) ? ($change['to'] ?? null) : null])
                ->all(),
        ])->values();
    }
}
