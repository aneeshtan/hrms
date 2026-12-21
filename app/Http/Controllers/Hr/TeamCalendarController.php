<?php

namespace App\Http\Controllers\Hr;

use App\Hr\CompanyFilter;
use App\Hr\HrAccess;
use App\Hr\TeamCalendar;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The team calendar page: a week or a month of leave, a row a person, fifty people a page. Open to HR,
 * to country and general managers with a viewer grant, and to reporting managers (App\Hr\TeamCalendar decides whose
 * rows each sees). HR and viewers filter by company, and with several companies in their scope start on one.
 */
class TeamCalendarController extends Controller
{
    public function __invoke(Request $request, TeamCalendar $calendar, CompanyFilter $companyFilter, HrAccess $access): View
    {
        $viewer = $request->user();
        abort_unless($calendar->canOpen($viewer), 403);

        $input = $request->validate([
            'view' => ['nullable', Rule::in(['week', 'month'])],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'company' => ['nullable', 'string', 'max:10'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $filter = $calendar->readsScope($viewer)
            ? $companyFilter->resolve($viewer, $input['company'] ?? null, managedOnly: $access->manages($viewer))
            : ['options' => collect(), 'selected' => null];

        $view = $input['view'] ?? 'week';
        $zone = (string) config('app.schedule_timezone', 'Asia/Dubai');
        $today = CarbonImmutable::parse(CarbonImmutable::now($zone)->toDateString(), $zone);
        $date = isset($input['date']) ? CarbonImmutable::parse($input['date'], $zone) : $today;

        [$from, $to, $previous, $next] = $view === 'month'
            ? [$date->startOfMonth(), $date->endOfMonth()->startOfDay(), $date->startOfMonth()->subMonth(), $date->startOfMonth()->addMonth()]
            : [$date->startOfWeek(), $date->startOfWeek()->addDays(6), $date->startOfWeek()->subWeek(), $date->startOfWeek()->addWeek()];

        $keep = array_filter(['company' => $input['company'] ?? null, 'q' => $input['q'] ?? null]);

        return view('hr.calendar.index', $calendar->build($viewer, $from, $to, [
            'company' => $filter['selected'],
            'search' => $input['q'] ?? null,
            'page' => (int) $request->query('page', 1),
        ]) + [
            'companies' => $filter['options'],
            'selectedCompany' => $filter['selected'],
            'search' => $input['q'] ?? '',
            'view' => $view,
            'from' => $from,
            'to' => $to,
            'title' => $view === 'month' ? $from->format('F Y') : $from->format('j M').' to '.$to->format('j M Y'),
            'previous' => route('hr.calendar.index', ['view' => $view, 'date' => $previous->toDateString()] + $keep),
            'next' => route('hr.calendar.index', ['view' => $view, 'date' => $next->toDateString()] + $keep),
            'thisPeriod' => route('hr.calendar.index', ['view' => $view] + $keep),
            'isNow' => $today->betweenIncluded($from, $to),
            'weekLink' => route('hr.calendar.index', ['view' => 'week', 'date' => ($today->betweenIncluded($from, $to) ? $today : $from)->toDateString()] + $keep),
            'monthLink' => route('hr.calendar.index', ['view' => 'month', 'date' => $from->toDateString()] + $keep),
            'keep' => $keep,
        ]);
    }
}
