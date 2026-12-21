<?php

namespace App\Http\Controllers\Hr;

use App\Hr\Org\OrgChart;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The org chart page. Everyone on staff opens it and sees their own reach (App\Hr\Org\OrgChart); the page lists the
 * top of the chart and the script reads each level below when it is opened, and finds a person by name.
 */
class OrgChartController extends Controller
{
    public function __construct(private readonly OrgChart $chart) {}

    public function index(Request $request): View
    {
        $viewer = $request->user();
        $companies = $this->chart->companiesFor($viewer);
        $companyId = $this->companyId($request, $companies->pluck('id')->all());

        return view('hr.org-chart.index', [
            'seesPart' => $this->chart->seesPart($viewer),
            'companies' => $companies,
            'companyId' => $companyId,
            'top' => $this->chart->level($viewer, null, $companyId),
        ]);
    }

    /** One level of the chart, under a person or at the top. */
    public function nodes(Request $request): JsonResponse
    {
        $viewer = $request->user();
        $parent = $request->query('parent');

        return response()->json($this->chart->level(
            $viewer,
            is_numeric($parent) ? (int) $parent : null,
            $this->companyId($request, $this->chart->companiesFor($viewer)->pluck('id')->all()),
        ));
    }

    /** People found by name, each with the line down to them. */
    public function find(Request $request): JsonResponse
    {
        $viewer = $request->user();
        $text = $request->query('q');

        return response()->json(['matches' => $this->chart->find(
            $viewer,
            is_string($text) ? mb_substr($text, 0, 80) : '',
            $this->companyId($request, $this->chart->companiesFor($viewer)->pluck('id')->all()),
        )]);
    }

    /**
     * The company the chart is narrowed to, only when it is one the person may choose.
     *
     * @param  list<int>  $allowed
     */
    private function companyId(Request $request, array $allowed): ?int
    {
        $companyId = $request->integer('company');

        return $companyId > 0 && in_array($companyId, $allowed, true) ? $companyId : null;
    }
}
