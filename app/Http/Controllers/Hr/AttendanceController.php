<?php

namespace App\Http\Controllers\Hr;

use App\Hr\Attendance\AttendanceAccess;
use App\Hr\Attendance\AttendanceBook;
use App\Hr\Attendance\AttendanceImports;
use App\Hr\Attendance\AttendanceSettings;
use App\Hr\Attendance\AttendanceSummary;
use App\Hr\Attendance\BiostarDailyReport;
use App\Hr\Attendance\ClockIn;
use App\Hr\Attendance\ClockSites;
use App\Hr\Attendance\DayStatus;
use App\Hr\Attendance\DoorStart;
use App\Hr\Attendance\Explanations;
use App\Hr\Attendance\Overtime;
use App\Hr\Attendance\OvertimeRates;
use App\Hr\CompanyFilter;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\Org\Organisation;
use App\Hr\OwnRecord;
use App\Hr\Rewards\CsvSheet;
use App\Hr\Shifts\Rosters;
use App\Hr\Shifts\ShiftFor;
use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\EmployeeProfile;
use App\Models\HrAttendanceDay;
use App\Models\HrAttendanceExplanation;
use App\Models\HrAttendanceImport;
use App\Models\HrClockPunch;
use App\Models\User;
use App\Team\Departments;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The Attendance page. HR see the people they look after, link scanner IDs to them and set the office hours of their
 * companies; HR for the whole group also upload door scanner files, set the company-wide hours and start door
 * attendance. A country or general manager with a viewer grant reads the people it covers. A reporting manager sees
 * their direct reports; everyone sees their own month and explains a missing punch, a late arrival or an absence
 * there. The board and the month grid show fifty people a page, filtered by company, department and name in the
 * database; with several companies in scope the page starts on one.
 */
class AttendanceController extends Controller
{
    public function __construct(
        private readonly AttendanceAccess $access,
        private readonly AttendanceBook $book,
        private readonly DoorStart $door,
        private readonly AttendanceImports $imports,
        private readonly AttendanceSettings $settings,
        private readonly Explanations $explanations,
        private readonly Overtime $overtime,
        private readonly HrAccess $hrAccess,
        private readonly CompanyFilter $companyFilter,
        private readonly ShiftFor $shiftFor,
        private readonly ClockSites $clockSites,
        private readonly ClockIn $clock,
        private readonly OvertimeRates $overtimeRates,
        private readonly Rosters $rosters,
        private readonly OwnRecord $ownRecord,
    ) {}

    /** People a page on the board and the month grid. */
    public const PER_PAGE = 50;

    /** The most people offered when linking a scanner ID. */
    public const LINK_CHOICES = 500;

    public function index(Request $request, Organisation $organisation): View
    {
        $viewer = $request->user();
        $viewer->load('employeeProfile.grade');
        $this->clockSites->forget();
        $this->shiftFor->forget();
        $today = app(LeaveDesk::class)->todayFor($viewer);
        $date = $this->date($request->query('date'), $today);
        $month = $this->month($request->query('month'), $today);
        $managesHr = $this->access->managesHr($viewer);
        $managesGroup = $this->access->managesGroup($viewer);
        $readsScope = $this->access->readsScope($viewer);
        $seesOthers = $this->access->seesOthers($viewer);
        $companyFilter = $readsScope
            ? $this->companyFilter->resolve($viewer, $request->query('company'), managedOnly: $managesHr)
            : ['options' => collect(), 'selected' => (int) $request->query('company') ?: null];
        $filters = [
            'company' => $companyFilter['selected'] ?? ($readsScope && $companyFilter['options']->count() > 1 ? CompanyFilter::ALL : null),
            'department' => (int) $request->query('department') ?: null,
            'status' => array_key_exists((string) $request->query('status'), DayStatus::STATUSES) ? (string) $request->query('status') : null,
            'q' => mb_substr(trim((string) $request->query('q')), 0, 100) ?: null,
        ];

        $myMonth = $this->book->grid(collect([$viewer]), $month, $month->endOfMonth()->startOfDay())[$viewer->id];
        $data = [
            'today' => $today,
            'date' => $date,
            'month' => $month,
            'filters' => $filters,
            'managesHr' => $managesHr,
            'managesGroup' => $managesGroup,
            'readsScope' => $readsScope,
            'seesOthers' => $seesOthers,
            'myMonth' => $myMonth,
            'myTotals' => AttendanceSummary::totals($myMonth, $this->settings->overtimeEligible($viewer)),
            'myScannerId' => $viewer->employeeProfile?->scanner_user_id,
            'myExplanations' => $this->explanations->mine($viewer),
            'myPaidOvertime' => $this->settings->overtimeEligible($viewer),
            'countsLateness' => $this->settings->countsLateness(),
            'myHours' => $this->settings->hoursOf($viewer),
            'countsFrom' => $this->door->from(),
            'doorCounts' => $this->door->counts($today),
            'myShifts' => $this->shiftFor->forPeople(collect([$viewer]), CarbonImmutable::parse($today->toDateString(), 'UTC'), CarbonImmutable::parse($today->toDateString(), 'UTC')->addDays(13))[$viewer->id],
            'clockEnabled' => $this->clockSites->enabledFor($viewer),
            'clockAnywhere' => $this->clockSites->anywhereFor($viewer),
            'myPunches' => $this->clockSites->enabledFor($viewer) ? $this->clock->todays($viewer) : collect(),
            'setsRoster' => $this->rosters->setsAny($viewer),
        ];
        $data['clockNext'] = $data['myPunches']->last()?->direction === HrClockPunch::IN ? HrClockPunch::OUT : HrClockPunch::IN;

        if ($seesOthers) {
            $page = $this->access->scope($viewer, Departments::staff(User::query()))
                ->when($companyFilter['selected'] !== null, fn ($query) => $this->companyFilter->constrain($query, $companyFilter['selected']))
                ->when($filters['department'] !== null, fn ($query) => $query->where('department_id', $filters['department']))
                ->when($filters['q'] !== null, fn ($query) => $query->where('name', 'like', '%'.addcslashes((string) $filters['q'], '%_\\').'%'))
                ->with(['employeeProfile.company:id,name', 'employeeProfile.grade:id,code', 'department:id,name'])
                ->orderBy('name')
                ->orderBy('id')
                ->paginate(self::PER_PAGE, ['*'], 'page')
                ->withQueryString();
            $people = $page->getCollection();
            $board = $this->book->grid($people, $date, $date);
            $grid = $this->book->grid($people, $month, $month->endOfMonth()->startOfDay());

            $data += [
                'boardPeople' => $people->filter(fn (User $person): bool => $filters['status'] === null || $board[$person->id][$date->toDateString()]->status === $filters['status'])->values(),
                'board' => $board,
                'gridPeople' => $people,
                'peoplePage' => $page,
                'grid' => $grid,
                'gridTotals' => $people->mapWithKeys(fn (User $person): array => [$person->id => AttendanceSummary::totals($grid[$person->id], $this->settings->overtimeEligible($person))])->all(),
                'paidOvertime' => $people->mapWithKeys(fn (User $person): array => [$person->id => $this->settings->overtimeEligible($person)])->all(),
                'explanationsWaiting' => $this->explanations->waitingFor($viewer),
                'overtimeWaiting' => $this->overtime->waitingFor($viewer),
                'companies' => $readsScope ? $companyFilter['options'] : $people->map(fn (User $person) => $person->employeeProfile?->company)->filter()->unique('id')->values(),
                'departments' => $readsScope ? Department::query()->orderBy('sort_order')->orderBy('name')->get(['id', 'name']) : $people->map(fn (User $person) => $person->department)->filter()->unique('id')->values(),
            ];
        }

        if ($managesHr) {
            $managed = $this->access->managed($viewer);
            $unlinked = $managed->constrainUsers(Departments::staff(User::query()))
                ->whereDoesntHave('employeeProfile', fn ($query) => $query->whereNotNull('scanner_user_id'))
                ->orderBy('name')
                ->limit(self::LINK_CHOICES + 1)
                ->get(['id', 'name']);
            $hourCompanies = $managesGroup ? $organisation->companies()->values() : $companyFilter['options'];

            $data += [
                'justImported' => $managesGroup ? HrAttendanceImport::query()->whereIn('id', (array) session('attendance_imports', []))->orderBy('id')->get() : collect(),
                'recentImports' => $managesGroup ? HrAttendanceImport::query()->with('user:id,name')->latest('id')->limit(10)->get() : collect(),
                'unmatched' => $managesGroup ? $this->imports->unmatched() : collect(),
                'unlinkedStaff' => $unlinked->take(self::LINK_CHOICES),
                'unlinkedCapped' => $unlinked->count() > self::LINK_CHOICES,
                'hoursDefault' => $this->settings->hoursFor(null),
                'doorReady' => $this->door->readiness(),
                'scannerDateOrder' => $this->settings->scannerDateOrder(),
                'hourCompanies' => $hourCompanies,
                'hoursByCompany' => $hourCompanies->mapWithKeys(fn ($company): array => [$company->id => $this->settings->hoursFor($company->id)])->all(),
                'clockSites' => $this->clockSites->all(),
                'ratesByCompany' => $hourCompanies->mapWithKeys(fn ($company): array => [$company->id => $this->overtimeRates->ratesFor($company->id)])->all(),
                'phonePunches' => $managed->constrainByUser(HrClockPunch::query())
                    ->when($companyFilter['selected'] !== null, fn ($query) => $query->whereIn('user_id', $this->companyFilter->constrain(User::query(), $companyFilter['selected'])->select('users.id')))
                    ->whereDate('work_date', $date->toDateString())
                    ->with('user:id,name')
                    ->orderBy('punched_at')
                    ->limit(200)
                    ->get(),
                'anywherePeople' => $managed->constrainUsers(Departments::staff(User::query()))
                    ->whereHas('employeeProfile', fn ($query) => $query->where('clock_anywhere', true))
                    ->orderBy('name')->limit(200)->get(['id', 'name']),
            ];
        }

        return view('hr.attendance.index', $data);
    }

    /**
     * HR for the whole group uploads one or more Daily report files. Scanner IDs are one list for the whole group and a
     * file holds everyone the scanners saw, so a file is not tied to one company.
     */
    public function upload(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->hrAccess->authorizeGroup($request->user());

        $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:20'],
            'files.*' => ['required', 'file', 'max:5120', 'extensions:csv,txt'],
        ], ['files.required' => 'Choose at least one CSV file exported from BioStar.', 'files.*.extensions' => 'Upload the Daily report as a CSV file.']);

        $done = collect($request->file('files'))->map(fn (UploadedFile $file): HrAttendanceImport => $this->imports->import(
            (string) file_get_contents((string) $file->getRealPath()),
            $file->getClientOriginalName(),
            HrAttendanceImport::UPLOAD,
            $request->user(),
        ));

        return $this->back('imports')
            ->with('attendance_imports', $done->pluck('id')->all())
            ->with('hr_status', $done->count() === 1 ? 'The file is read. The summary is below.' : $done->count().' files are read. The summaries are below.');
    }

    /**
     * HR for the whole group links scanner IDs seen in imports to people, several at once. The IDs not linked yet are
     * the scanners' whole list, with the names the files give, so they stay with HR for the whole group.
     */
    public function link(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->hrAccess->authorizeGroup($request->user());

        $input = $request->validate(['links' => ['required', 'array'], 'links.*' => ['nullable', 'integer']]);
        $linked = 0;

        foreach ($input['links'] as $scannerId => $userId) {
            if (empty($userId)) {
                continue;
            }

            $person = Departments::staff(User::query())->findOrFail((int) $userId);
            $this->hrAccess->authorizePerson($request->user(), $person);

            if (! $this->ownRecord->mayKeep($request->user(), $person)) {
                return $this->back('unmatched')->with('hr_error', OwnRecord::REFUSED);
            }

            try {
                $this->imports->link($person, (string) $scannerId, $request->user());
                $linked++;
            } catch (LeaveDenied $denied) {
                return $this->back('unmatched')->with('hr_error', $denied->getMessage());
            }
        }

        return $this->back('unmatched')->with('hr_status', $linked === 0 ? 'Nothing was linked: choose a person for at least one scanner ID.' : $linked.' scanner '.($linked === 1 ? 'ID is' : 'IDs are').' linked and their days attached.');
    }

    /** HR sets or clears one person's scanner ID from their staff file. Never their own (OwnRecord). */
    public function linkOne(Request $request, User $member): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        abort_if($member->role?->isMachine(), 404);
        $this->hrAccess->authorizePerson($request->user(), $member);

        if (! $this->ownRecord->mayKeep($request->user(), $member)) {
            return redirect()->to(route('hr.people.file', $member).'#change-requests')->with('hr_error', OwnRecord::REFUSED);
        }

        $input = $request->validate(['scanner_user_id' => ['nullable', 'string', 'max:40']]);
        $back = redirect()->to(route('hr.people.file', $member).'#attendance');
        $scannerId = BiostarDailyReport::scannerId((string) ($input['scanner_user_id'] ?? ''));

        if ($scannerId !== '' && ! $this->hrAccess->managesGroup($request->user())
            && HrAttendanceDay::query()->whereNull('user_id')->where('scanner_user_id', $scannerId)->exists()) {
            return $back->with('hr_error', 'Scanner ID '.$scannerId.' has days from the scanner files that are not linked to anyone yet. Ask HR for the whole group to link it.')->withInput();
        }

        try {
            $this->imports->link($member, $input['scanner_user_id'] ?? null, $request->user());
        } catch (LeaveDenied $denied) {
            return $back->with('hr_error', $denied->getMessage())->withInput();
        }

        return $back->with('hr_status', $member->name.'\'s door scanner ID is saved.');
    }

    public function saveSettings(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate([
            'hours' => ['required', 'array'],
            'hours.*.start' => ['nullable', 'string', 'max:5'],
            'hours.*.end' => ['nullable', 'string', 'max:5'],
            'hours.*.grace' => ['nullable', 'integer', 'min:0', 'max:180'],
            'hours.*.overtime_types' => ['nullable', 'array'],
            'hours.*.overtime_types.*' => [Rule::in(array_keys(EmployeeProfile::EMPLOYMENT_TYPES))],
            'hours.*.overtime_grades' => ['nullable', 'string', 'max:200'],
            'count_lateness' => ['nullable', 'boolean'],
            'scanner_date_order' => ['nullable', Rule::in(array_keys(BiostarDailyReport::DATE_ORDERS))],
        ]);

        $actor = $request->user();

        if (! $this->hrAccess->managesGroup($actor)) {
            foreach (array_keys($input['hours']) as $key) {
                if ($key !== 'default') {
                    $this->hrAccess->authorizeCompany($actor, (int) $key);
                }
            }
        }

        try {
            $this->settings->save($input['hours'], $request->boolean('count_lateness'), $actor, $input['scanner_date_order'] ?? null, $this->hrAccess->managed($actor));
        } catch (LeaveDenied $denied) {
            return $this->back('settings')->with('hr_error', $denied->getMessage())->withInput();
        }

        return $this->back('settings')->with('hr_status', 'Office hours, overtime rules and the scanner date order are saved.');
    }

    /**
     * HR for the whole group starts door attendance from a day, or stops it, from which time nobody is asked about
     * missed days. It applies to everyone.
     */
    public function saveStart(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->hrAccess->authorizeGroup($request->user());

        if ($request->boolean('stop')) {
            $this->door->stop($request->user());

            return $this->back('door-start')->with('hr_status', 'Door attendance is stopped. Nobody is shown as absent or asked to explain a day.');
        }

        $input = $request->validate([
            'counts_from' => ['required', 'date_format:Y-m-d'],
            'told' => ['accepted'],
        ], ['counts_from.required' => 'Choose the first day that counts.', 'told.accepted' => 'Tell everyone to use the door first, then tick the box.']);

        try {
            $this->door->start(CarbonImmutable::parse($input['counts_from'], 'UTC'), $request->user());
        } catch (LeaveDenied $denied) {
            return $this->back('door-start')->with('hr_error', $denied->getMessage())->withInput();
        }

        return $this->back('door-start')->with('hr_status', 'Door attendance counts from '.CarbonImmutable::parse($input['counts_from'])->format('l j F Y').'.');
    }

    /**
     * The month for payroll as CSV: everyone on the viewer's board (the people HR look after, a viewer's people, a
     * manager's direct reports), or one company with its branches when one is given. Worked out a few hundred people
     * at a time.
     */
    public function download(Request $request): StreamedResponse
    {
        $viewer = $request->user();
        abort_unless($this->access->seesOthers($viewer), 403);

        $month = $this->month($request->query('month'), LeaveDesk::today());
        $companyId = (int) $request->query('company') ?: null;
        $people = $this->access->scope($viewer, Departments::staff(User::query()))
            ->when($companyId !== null, fn ($query) => $this->companyFilter->constrain($query, $companyId))
            ->with(['employeeProfile.company:id,name', 'employeeProfile.grade:id,code', 'department:id,name'])
            ->orderBy('name')
            ->get();
        $grid = [];

        foreach ($people->chunk(200) as $batch) {
            $grid += $this->book->grid($batch->values(), $month, $month->endOfMonth()->startOfDay());
        }

        $dates = array_keys($grid[$people->first()?->id] ?? []);

        $rows = $people->map(function (User $person) use ($grid): array {
            $totals = AttendanceSummary::totals($grid[$person->id], $this->settings->overtimeEligible($person));

            return array_merge([
                $person->name,
                $person->employeeProfile?->employee_no ?? '',
                $person->employeeProfile?->scanner_user_id ?? '',
                $person->employeeProfile?->company?->name ?? '',
                $person->department?->name ?? '',
                $totals['working_days'],
                $totals['present_days'],
                $totals['unexplained_absence_days'],
                $totals['late_days'],
                $totals['overtime_hours_approved'],
                $totals['unpaid_leave_days'],
            ], array_map(fn (DayStatus $day): string => $day->letter(), array_values($grid[$person->id])));
        });
        $csv = CsvSheet::write(array_merge(
            ['Person', 'Employee no', 'Scanner ID', 'Company', 'Department', 'Working days', 'Present days', 'Unexplained absence days', 'Late days', 'Overtime hours approved', 'Unpaid leave days'],
            array_map(fn (string $date): string => substr($date, 8, 2), $dates),
        ), $rows);

        return response()->streamDownload(function () use ($csv): void {
            echo $csv;
        }, 'attendance-'.$month->format('Y-m').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    /** A person explains one of their own days. */
    public function explain(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'work_date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'max:500'],
            'corrected_in' => ['nullable', 'date_format:H:i'],
            'corrected_out' => ['nullable', 'date_format:H:i'],
        ], ['reason.required' => 'Say what happened that day.']);

        try {
            $this->explanations->explain($request->user(), $input);
        } catch (LeaveDenied $denied) {
            return $this->back('my-month')->with('hr_error', $denied->getMessage())->withInput();
        }

        return $this->back('my-month')->with('hr_status', 'Your explanation is with your manager. You are told in the bell when it is decided.');
    }

    public function decideExplanation(Request $request, HrAttendanceExplanation $explanation): RedirectResponse
    {
        $input = $request->validate([
            'decision' => ['required', Rule::in(['accept', 'reject'])],
            'note' => ['nullable', 'string', 'max:200'],
        ]);
        abort_unless($this->explanations->canDecide($request->user(), $explanation), 403);

        try {
            $this->explanations->decide($explanation, $request->user(), $input['decision'] === 'accept', $input['note'] ?? null);
        } catch (LeaveDenied $denied) {
            return $this->back('explanations')->with('hr_error', $denied->getMessage());
        }

        return $this->back('explanations')->with('hr_status', 'The explanation is '.($input['decision'] === 'accept' ? 'accepted' : 'rejected').' and '.$explanation->user?->name.' is told.');
    }

    public function decideOvertime(Request $request, HrAttendanceDay $day): RedirectResponse
    {
        $input = $request->validate(['approved_minutes' => ['required', 'integer', 'min:0', 'max:1440']]);
        abort_unless($day->user !== null && $this->access->canDecide($request->user(), $day->user), 403);

        try {
            $this->overtime->decide($day, $request->user(), (int) $input['approved_minutes']);
        } catch (LeaveDenied $denied) {
            return $this->back('overtime')->with('hr_error', $denied->getMessage());
        }

        return $this->back('overtime')->with('hr_status', 'Overtime for '.$day->user?->name.' on '.$day->work_date->format('j M').' is saved.');
    }

    private function date(mixed $value, CarbonImmutable $today): CarbonImmutable
    {
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))) {
            return CarbonImmutable::parse($value, 'UTC')->startOfDay();
        }

        return $today;
    }

    private function month(mixed $value, CarbonImmutable $today): CarbonImmutable
    {
        if (is_string($value) && preg_match('/^(\d{4})-(\d{2})$/', $value, $m) === 1 && (int) $m[2] >= 1 && (int) $m[2] <= 12) {
            return CarbonImmutable::create((int) $m[1], (int) $m[2], 1, 0, 0, 0, 'UTC');
        }

        return $today->startOfMonth();
    }

    private function back(string $anchor): RedirectResponse
    {
        return redirect()->to(route('hr.attendance.index').'#'.$anchor);
    }
}
