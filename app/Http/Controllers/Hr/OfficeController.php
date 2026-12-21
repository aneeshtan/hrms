<?php

namespace App\Http\Controllers\Hr;

use App\Audit\AuditLogger;
use App\Hr\Attendance\AttendanceSettings;
use App\Hr\Office\OfficeSites;
use App\Hr\Office\SiteFloor;
use App\Hr\Office\SiteLiveOffice;
use App\Http\Controllers\Controller;
use App\Http\Requests\SaveSiteOfficeLayoutRequest;
use App\Models\HrCompany;
use App\Models\OfficeLayout;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

/**
 * Live office: one site at a time (a company or branch), with two tabs. Today shows the site's floor
 * with who is in, late, away or not in yet, for HR and viewers whose scope covers the site and administrators. Office
 * layout is the site's floor plan: read by them and by the people placed at the site, changed by HR who look after it
 * and administrators. The site picker offers only the sites the viewer may open. Every saved change is audited.
 *
 * The site in the address is checked against the viewer's access on every request; a site outside it is refused.
 */
class OfficeController extends Controller
{
    public function __construct(
        private readonly OfficeSites $sites,
        private readonly SiteFloor $floor,
        private readonly SiteLiveOffice $office,
        private readonly AuditLogger $audit,
        private readonly AttendanceSettings $hours,
    ) {}

    public function index(Request $request): View
    {
        $viewer = $request->user();
        $sites = $this->sites->sitesFor($viewer);
        $choice = $this->sites->choose($viewer, $sites, $request->query('company'));
        abort_if($choice['refused'], 403, 'That site is outside the sites you may open.');
        $site = $choice['site'];
        $showsToday = $site !== null && $this->sites->canSeeToday($viewer, $site);

        return view('hr.office.index', [
            'sites' => $sites,
            'site' => $site,
            'showsToday' => $showsToday,
            'canEdit' => $site !== null && $this->sites->canEdit($viewer, $site),
            'plan' => $site === null ? null : $this->floor->forSite($site),
            'startTab' => ! $showsToday || $request->query('tab') === 'layout' ? 'layout' : 'live',
            'recordDays' => SiteLiveOffice::RECORD_DAYS,
            'zone' => $site === null ? null : $this->office->timezoneOf($site),
            'hours' => $site === null ? null : $this->hours->hoursFor($site->id),
            'countsLateness' => $this->hours->countsLateness(),
        ]);
    }

    /** The site's plan for the Office layout tab; a page whose version is current gets only the version back. */
    public function plan(Request $request, int $company): JsonResponse
    {
        $site = HrCompany::query()->findOrFail($company);
        abort_unless($this->sites->canRead($request->user(), $site), 403, 'That site is outside the sites you may open.');

        $version = $this->floor->version($site);
        if ($request->filled('version') && $request->integer('version') === $version) {
            return response()->json(['version' => $version]);
        }

        return response()->json($this->floor->forSite($site));
    }

    public function savePlan(SaveSiteOfficeLayoutRequest $request, int $company): JsonResponse
    {
        $site = $request->site() ?? abort(404);
        $operations = $request->operations();
        $version = $this->floor->apply($site, $operations, $request->user());
        Cache::forget(SiteLiveOffice::cacheKey($site->id, null));

        $this->audit->record('office_layout_saved', $request->user(), 'office_layout', (int) OfficeLayout::query()->where('company_id', $site->id)->value('id'), null, [
            'company_id' => $site->id,
            'version' => $version,
            'placed' => array_values(array_column(array_filter($operations, fn (array $operation): bool => $operation['op'] === 'upsert'), 'id')),
            'removed' => array_values(array_column(array_filter($operations, fn (array $operation): bool => $operation['op'] === 'remove'), 'id')),
        ]);

        return response()->json($this->floor->forSite($site));
    }

    /** Today on the site, or a past day as a record with ?date=Y-m-d (the site's own date). */
    public function today(Request $request, int $company): JsonResponse
    {
        $site = HrCompany::query()->findOrFail($company);
        abort_unless($this->sites->canSeeToday($request->user(), $site), 403, 'You do not have access to today at this site.');

        $today = CarbonImmutable::parse($this->office->todayOf($site));
        $date = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$today->toDateString(), 'after_or_equal:'.$today->subDays(SiteLiveOffice::RECORD_DAYS)->toDateString()],
        ])['date'] ?? null;

        return response()->json(['data' => $this->office->cached($site, $date)]);
    }
}
