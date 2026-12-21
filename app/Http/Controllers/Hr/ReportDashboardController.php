<?php

namespace App\Http\Controllers\Hr;

use App\Hr\Reports\Builder\Audience;
use App\Hr\Reports\ReportDashboard;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The Dashboard tab of the Reports page: tiles and charts over the people the viewer may read (a manager: their team)
 * and the viewer's pinned reports. Open to everyone who may open the Reports page.
 */
class ReportDashboardController extends Controller
{
    public function __invoke(Request $request, ReportDashboard $dashboard): View
    {
        $audience = Audience::for($request->user());
        abort_unless($audience->canRun(), 403);

        return view('hr.reports.dashboard', $dashboard->for($audience));
    }
}
