<?php

namespace App\Http\Controllers\Hr\Api;

use App\Audit\AuditLogger;
use App\Hr\Access\Scope;
use App\Hr\Payroll\PayrollRuns;
use App\Http\Resources\Hr\PayrollInputResource;
use App\Http\Resources\Hr\PayrollRunResource;
use App\Models\HrPayrollRun;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * GET /api/hr/v1/payroll-runs and /api/hr/v1/payroll-runs/{id}/inputs (read:payroll-inputs): the payroll runs someone
 * other than their preparer has checked (checked, sent or locked), and each one's inputs, pay included, as the payroll
 * provider's file has them. A run is sent only when the client reaches every company it pays; any other run answers
 * 404. Every read of a run's inputs is in the audit log, like a download of the provider's file.
 */
class PayrollController extends ApiController
{
    /** The statuses of a run whose inputs are approved. */
    public const APPROVED = [HrPayrollRun::CHECKED, HrPayrollRun::SENT, HrPayrollRun::LOCKED];

    public function __construct(
        private readonly PayrollRuns $runs,
        private readonly AuditLogger $audit,
    ) {}

    public function runs(Request $request): JsonResponse
    {
        $this->query($request, [
            'year' => ['sometimes', 'integer', 'min:2000', 'max:2100'],
            'month' => ['sometimes', 'integer', 'min:1', 'max:12'],
        ]);
        $scope = $this->dataScope($request);
        $since = $this->updatedSince($request);
        $runs = HrPayrollRun::query()->whereIn('status', self::APPROVED)->orderByDesc('year')->orderByDesc('month')->orderBy('id');

        foreach (['year', 'month'] as $field) {
            if ($request->filled($field)) {
                $runs->where($field, (int) $request->query($field));
            }
        }

        if ($since !== null) {
            $runs->where('updated_at', '>=', $since);
        }

        $visible = $runs->limit(2000)->get()->filter(fn (HrPayrollRun $run): bool => $this->covers($scope, $run))->values();
        $perPage = $this->perPage($request);
        $current = max(1, (int) $request->query('page', 1));
        $page = new LengthAwarePaginator($visible->forPage($current, $perPage)->values(), $visible->count(), $perPage, $current);

        return response()->json(['data' => PayrollRunResource::collection($page->getCollection())->resolve($request), 'meta' => $this->meta($page)]);
    }

    public function inputs(Request $request, int $run): JsonResponse
    {
        $this->query($request);
        $found = HrPayrollRun::query()->whereKey($run)->whereIn('status', self::APPROVED)->first();
        abort_unless($found instanceof HrPayrollRun && $this->covers($this->dataScope($request), $found), 404);

        $lines = $found->lines()->getQuery()->with(['user:id,name', 'costCentre:id,code']);
        $page = $this->page($request, $lines, 'hr_payroll_run_lines.id');

        $this->audit->record('hr_api_payroll_inputs_read', null, 'hr_payroll_run', $found->id, null, null, [
            'client_id' => $this->client($request)->id,
            'client' => $this->client($request)->name,
            'page' => $page->currentPage(),
            'rows' => $page->count(),
            'shown' => ['pay'],
        ]);

        return response()->json([
            'data' => PayrollInputResource::collection($page->getCollection())->resolve($request),
            'run' => (new PayrollRunResource($found))->resolve($request),
            'meta' => $this->meta($page),
        ]);
    }

    private function covers(Scope $scope, HrPayrollRun $run): bool
    {
        foreach ($this->runs->companyIdsOf($run) as $companyId) {
            if (! $scope->coversCompany($companyId)) {
                return false;
            }
        }

        return true;
    }
}
