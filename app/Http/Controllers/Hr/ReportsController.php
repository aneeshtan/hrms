<?php

namespace App\Http\Controllers\Hr;

use App\Hr\Access\HrScopes;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\Reports\Builder\Column;
use App\Hr\Reports\Builder\TableFile;
use App\Hr\Reports\BulkUpload;
use App\Hr\Reports\EmployeeMaster;
use App\Hr\Reports\ReportSchedules;
use App\Hr\Reports\Workforce;
use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\EmployeeProfile;
use App\Models\HrReportSchedule;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * HR reports: the workforce figures, the employee master, filling employee files from a CSV file, and reports sent on
 * a schedule. The figures count only the people the reader may see: HR the people they look after, a country manager
 * (a viewer grant) the people the grant opens, read only. Everything else needs Manage HR, except that a reporting
 * manager may open the Reports page and sees one card about their own direct reports there.
 */
class ReportsController extends Controller
{
    /** How long a checked file is kept, in minutes, waiting for HR to apply it. */
    private const CHECKED_FILE_MINUTES = 20;

    /** How many people the employee master shows on a page. */
    private const MASTER_PAGE = 50;

    public function __construct(
        private readonly HrAccess $access,
        private readonly HrScopes $scopes,
        private readonly Workforce $workforce,
    ) {}

    public function index(Request $request, ReportSchedules $schedules): View
    {
        $user = $request->user();
        $managesHr = $this->access->manages($user);
        $readsHr = $managesHr || $this->access->isViewer($user);
        $hasTeam = $this->workforce->hasTeam($user);
        abort_unless($readsHr || $hasTeam, 403);

        $today = LeaveDesk::today();
        $data = [
            'managesHr' => $managesHr,
            'readsHr' => $readsHr,
            'today' => $today,
            'team' => $hasTeam ? $this->workforce->team($user, $today) : null,
        ];

        if (! $readsHr) {
            return view('hr.reports.index', $data);
        }

        $asAt = $this->asAt($request);
        $figures = $this->workforce->forActor($user);
        $monthly = $figures->monthly($asAt);
        $visibleSchedules = $managesHr ? $schedules->visibleTo($user) : collect();
        $recipientIds = $visibleSchedules->flatMap(fn (HrReportSchedule $schedule): array => (array) $schedule->recipient_ids)->unique()->values()->all();

        return view('hr.reports.index', $data + [
            'asAt' => $asAt,
            'wholeGroup' => $figures->scope()->isAll(),
            'dashboard' => $figures->dashboard($today, $asAt->equalTo($today) ? $monthly : null),
            'monthly' => $monthly,
            'months' => $figures->months($asAt),
            'byDimension' => collect(Workforce::DIMENSIONS)->map(fn (string $label, string $dimension): array => $figures->monthlyBy($dimension, $asAt))->all(),
            'attrition' => $figures->attrition($asAt, $monthly),
            'leaveTaken' => $figures->leaveTaken($asAt->year),
            'expiring' => $figures->expiringDocuments($asAt),
            'byGrade' => $figures->byGrade($asAt),
            'byEmploymentType' => $figures->byEmploymentType($asAt),
            'payCost' => $figures->payCost($asAt, $this->scopes->pay($user)),
            'schedules' => $visibleSchedules,
            'recipients' => $managesHr ? $schedules->possibleRecipients() : collect(),
            'recipientNames' => User::query()->whereIn('id', $recipientIds)->pluck('name', 'id'),
        ]);
    }

    public function master(Request $request, EmployeeMaster $master): View
    {
        Gate::authorize(HrAccess::PERMISSION);
        [$filter, $withSensitive] = $this->masterFilter($request);
        $rows = $master->rows($filter, $withSensitive, $request->user());

        if ($withSensitive) {
            $master->noteExported($request->user(), $filter, count($rows), 'page');
        }

        $page = LengthAwarePaginator::resolveCurrentPage();
        $companies = $this->scopes->companiesFor($request->user());

        return view('hr.reports.master', [
            'filter' => $filter,
            'withSensitive' => $withSensitive,
            'columns' => $master->columns($withSensitive),
            'total' => count($rows),
            'rows' => (new LengthAwarePaginator(array_slice($rows, ($page - 1) * self::MASTER_PAGE, self::MASTER_PAGE), count($rows), self::MASTER_PAGE, $page, [
                'path' => $request->url(),
            ]))->withQueryString(),
            'companies' => $companies,
            'countries' => $companies->pluck('country')->unique()->sort()->values(),
            'departments' => Department::query()->orderBy('name')->pluck('name', 'id'),
            'grades' => $this->workforce->grades(),
            'today' => LeaveDesk::today(),
        ]);
    }

    /**
     * The employee master as a CSV file or an Excel workbook (?format=xlsx), written a chunk of people at a time. The
     * address has no file extension, so the request reaches the application.
     */
    public function masterDownload(Request $request, EmployeeMaster $master, TableFile $files): StreamedResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        [$filter, $withSensitive] = $this->masterFilter($request);
        $columns = $master->columns($withSensitive);
        $actor = $request->user();
        $fileName = 'employee-master-'.$filter['as_at']->toDateString();

        if ($request->query('format') === 'xlsx') {
            $dates = ['joined_on', 'probation_ends_on', 'left_on', 'date_of_birth'];
            $sheetColumns = collect($columns)->map(fn (string $label, string $key): Column => new Column($key, $label, in_array($key, $dates, true) ? Column::DATE : Column::TEXT, width: in_array($key, ['name', 'email', 'company'], true) ? 26 : 14))->all();

            return $files->download('xlsx', $fileName, [['title' => 'Employee master', 'columns' => $sheetColumns, 'rows' => $master->each($filter, $withSensitive, $actor)]],
                function (int $count) use ($master, $actor, $filter, $withSensitive): void {
                    if ($withSensitive) {
                        $master->noteExported($actor, $filter, $count, 'xlsx');
                    }
                });
        }

        return response()->streamDownload(function () use ($master, $filter, $withSensitive, $columns, $actor): void {
            $out = fopen('php://output', 'w');
            $count = $master->writeCsv($out, $columns, $master->each($filter, $withSensitive, $actor));
            fclose($out);

            if ($withSensitive) {
                $master->noteExported($actor, $filter, $count, 'csv');
            }
        }, $fileName.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store, private']);
    }

    /**
     * The workforce figures of the Reports page as a workbook (one sheet per table) or a CSV file (the tables one after
     * another), counted for the people the reader may see, as at the day asked for. Pay cost is included only where
     * the reader may see pay.
     */
    public function figuresDownload(Request $request, string $format, TableFile $files): StreamedResponse
    {
        $user = $request->user();
        abort_unless($this->access->manages($user) || $this->access->isViewer($user), 403);
        $asAt = $this->asAt($request);
        $figures = $this->workforce->forActor($user);
        $monthly = $figures->monthly($asAt);
        $months = $figures->months($asAt);
        $number = fn (string $key, string $label, int $width = 10): Column => new Column($key, $label, Column::NUMBER, width: $width);
        $text = fn (string $key, string $label, int $width = 24): Column => new Column($key, $label, Column::TEXT, width: $width);

        $sheets = [[
            'title' => 'Headcount by month',
            'columns' => ['month' => $text('month', 'Month', 12), 'headcount' => $number('headcount', 'Headcount'), 'joiners' => $number('joiners', 'Joined'), 'leavers' => $number('leavers', 'Left')],
            'rows' => array_map(fn (array $month): array => ['month' => $month['label']] + $month, $monthly),
        ]];

        foreach (Workforce::DIMENSIONS as $dimension => $label) {
            $columns = ['group' => $text('group', $label)];

            foreach ($months as $index => $month) {
                $columns['m'.$index] = $number('m'.$index, $month['label'], 9);
            }

            $columns += ['joiners' => $number('joiners', 'Joined'), 'leavers' => $number('leavers', 'Left'), 'attrition' => $number('attrition', 'Attrition %'), 'tenure' => $number('tenure', 'Average tenure (years)', 12)];
            $rows = [];

            foreach ($figures->monthlyBy($dimension, $asAt) as $group => $line) {
                $row = ['group' => (string) $group, 'joiners' => $line['joiners'], 'leavers' => $line['leavers'], 'attrition' => $line['attrition'], 'tenure' => $line['tenure']];

                foreach ($line['headcount'] as $index => $count) {
                    $row['m'.$index] = $count;
                }

                $rows[] = $row;
            }

            $sheets[] = ['title' => 'By '.strtolower($label), 'columns' => $columns, 'rows' => $rows];
        }

        $sheets[] = [
            'title' => 'Leave taken '.$asAt->year,
            'columns' => ['kind' => $text('kind', 'Kind of leave'), 'days' => $number('days', 'Days approved')],
            'rows' => array_map(fn (string $kind, float $days): array => ['kind' => $kind, 'days' => $days], array_keys($figures->leaveTaken($asAt->year)), array_values($figures->leaveTaken($asAt->year))),
        ];
        $sheets[] = [
            'title' => 'Documents expiring',
            'columns' => ['kind' => $text('kind', 'Document'), 'count' => $number('count', 'Expiring'), 'earliest' => new Column('earliest', 'First one expires', Column::DATE, width: 14)],
            'rows' => array_map(fn (array $row): array => ['kind' => $row['kind'], 'count' => $row['count'], 'earliest' => $row['earliest']->toDateString()], $figures->expiringDocuments($asAt)),
        ];
        $payCost = $figures->payCost($asAt, $this->scopes->pay($user));

        if ($payCost !== []) {
            $sheets[] = [
                'title' => 'Monthly pay cost',
                'columns' => ['country' => $text('country', 'Country', 9), 'company' => $text('company', 'Company or branch'), 'currency' => $text('currency', 'Currency', 9), 'people' => $number('people', 'People'), 'total' => new Column('total', 'Monthly total', Column::MONEY, width: 14)],
                'rows' => $payCost,
            ];
        }

        return $files->download($format, 'hr-figures-'.$asAt->toDateString(), $sheets);
    }

    public function upload(Request $request): View
    {
        Gate::authorize(HrAccess::PERMISSION);
        $asked = $request->query('kind');
        $kind = is_string($asked) && isset(BulkUpload::KINDS[$asked]) ? $asked : 'joiners';

        return view('hr.reports.upload', ['kind' => $kind, 'checked' => null, 'token' => null, 'applied' => session('hr_upload_applied')]);
    }

    /** The empty CSV file of one kind of upload, for HR to fill in. */
    public function template(string $kind, BulkUpload $upload): StreamedResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $csv = $upload->template($kind);

        return response()->streamDownload(function () use ($csv): void {
            echo $csv;
        }, 'employee-upload-'.$kind.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Step 1: checks the file and shows what is wrong with it and how many people it would change. Nothing is saved.
     * The rows read from the file are kept encrypted for a few minutes so HR can apply them without uploading again.
     */
    public function check(Request $request, BulkUpload $upload): View|RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate([
            'kind' => ['required', Rule::in(array_keys(BulkUpload::KINDS))],
            'file' => ['required', 'file', 'max:2048', 'extensions:csv,txt'],
        ], [
            'file.extensions' => 'Upload a CSV file. In Excel, use Save as and choose CSV UTF-8.',
            'file.max' => 'The file is larger than 2 MB. Split it into smaller files.',
        ]);

        try {
            $rows = $upload->read($input['kind'], (string) $request->file('file')->get());
        } catch (LeaveDenied $denied) {
            return redirect()->route('hr.reports.upload')->with('hr_error', $denied->getMessage());
        }

        $checked = $upload->check($input['kind'], $rows, $request->user());
        $token = null;

        if ($checked['changes'] !== []) {
            $token = Str::random(40);
            Cache::put(
                $this->cacheKey($request, $token),
                Crypt::encryptString((string) json_encode(['kind' => $input['kind'], 'rows' => $rows])),
                now()->addMinutes(self::CHECKED_FILE_MINUTES),
            );
        }

        return view('hr.reports.upload', ['kind' => $input['kind'], 'checked' => $checked, 'token' => $token, 'applied' => null]);
    }

    /** Step 2: checks the same rows again and saves the ones without problems. */
    public function apply(Request $request, BulkUpload $upload): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $input = $request->validate(['token' => ['required', 'string', 'size:40', 'alpha_num']]);
        $kept = Cache::pull($this->cacheKey($request, $input['token']));

        if (! is_string($kept)) {
            return redirect()->route('hr.reports.upload')->with('hr_error', 'The checked file is no longer held: it is kept for '.self::CHECKED_FILE_MINUTES.' minutes and applied once. Upload it again.');
        }

        /** @var array{kind: string, rows: list<array{row: int, cells: array<string, string>}>} $file */
        $file = json_decode(Crypt::decryptString($kept), true);

        try {
            $summary = $upload->apply($file['kind'], $file['rows'], $request->user());
        } catch (LeaveDenied $denied) {
            return redirect()->route('hr.reports.upload')->with('hr_error', $denied->getMessage());
        }

        $people = fn (int $count): string => $count.' '.($count === 1 ? 'person' : 'people');

        return redirect()->route('hr.reports.upload')
            ->with('hr_status', BulkUpload::KINDS[$file['kind']].': '.$people($summary['saved']).' saved.'
                .($summary['unchanged'] > 0 ? ' '.$summary['unchanged'].' already up to date.' : '')
                .($summary['with_errors'] > 0 ? ' '.$summary['with_errors'].' left out because of the problems listed below.' : ''))
            ->with('hr_upload_applied', $summary);
    }

    public function storeSchedule(Request $request, ReportSchedules $schedules): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate([
            'report_key' => ['required', Rule::in(array_keys(HrReportSchedule::REPORTS))],
            'frequency' => ['required', Rule::in(array_keys(HrReportSchedule::FREQUENCIES))],
            'recipient_ids' => ['required', 'array', 'min:1', 'max:50'],
            'recipient_ids.*' => ['integer'],
        ], ['recipient_ids.required' => 'Choose who the report is sent to.']);

        try {
            $schedule = $schedules->add($input, $request->user());
        } catch (LeaveDenied $denied) {
            return $this->backToSchedules()->with('hr_error', $denied->getMessage());
        }

        return $this->backToSchedules()->with('hr_status', $schedule->label().' is now sent '.strtolower(HrReportSchedule::FREQUENCIES[$schedule->frequency]).'.');
    }

    public function destroySchedule(Request $request, HrReportSchedule $hrReportSchedule, ReportSchedules $schedules): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        try {
            $schedules->remove($hrReportSchedule, $request->user());
        } catch (AuthorizationException $refused) {
            abort(403, $refused->getMessage());
        }

        return $this->backToSchedules()->with('hr_status', 'The schedule is removed.');
    }

    private function backToSchedules(): RedirectResponse
    {
        return redirect()->to(route('hr.reports.index').'#schedules');
    }

    /** The day the figures are read as at: the one asked for, never a day after today. */
    private function asAt(Request $request): CarbonImmutable
    {
        $input = $request->validate(['as_at' => ['nullable', 'date_format:Y-m-d']]);
        $today = LeaveDesk::today();
        $asAt = isset($input['as_at']) ? CarbonImmutable::parse($input['as_at'], 'UTC') : $today;

        return $asAt->gt($today) ? $today : $asAt;
    }

    /**
     * @return array{0: array{as_at: CarbonImmutable, status: string, company_id: int|null, country: string|null, department_id: int|null, grade_id: int|null, employment_type: string|null}, 1: bool}
     */
    private function masterFilter(Request $request): array
    {
        $input = $request->validate([
            'as_at' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['nullable', Rule::in(array_keys(EmployeeMaster::STATUSES))],
            'company_id' => ['nullable', 'integer'],
            'country' => ['nullable', 'string', 'alpha', 'size:2'],
            'department_id' => ['nullable', 'integer'],
            'grade_id' => ['nullable', 'integer'],
            'employment_type' => ['nullable', Rule::in(array_keys(EmployeeProfile::EMPLOYMENT_TYPES))],
            'sensitive' => ['nullable', 'boolean'],
        ]);

        return [[
            'as_at' => isset($input['as_at']) ? CarbonImmutable::parse($input['as_at'], 'UTC') : LeaveDesk::today(),
            'status' => $input['status'] ?? 'active',
            'company_id' => isset($input['company_id']) ? (int) $input['company_id'] : null,
            'country' => isset($input['country']) ? strtoupper($input['country']) : null,
            'department_id' => isset($input['department_id']) ? (int) $input['department_id'] : null,
            'grade_id' => isset($input['grade_id']) ? (int) $input['grade_id'] : null,
            'employment_type' => $input['employment_type'] ?? null,
        ], (bool) ($input['sensitive'] ?? false)];
    }

    private function cacheKey(Request $request, string $token): string
    {
        return 'hr-bulk-upload:'.$request->user()->id.':'.$token;
    }
}
