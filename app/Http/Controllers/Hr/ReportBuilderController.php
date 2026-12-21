<?php

namespace App\Http\Controllers\Hr;

use App\Audit\AuditLogger;
use App\Hr\Access\HrScopes;
use App\Hr\LeaveDenied;
use App\Hr\Reports\Builder\Audience;
use App\Hr\Reports\Builder\Catalogue;
use App\Hr\Reports\Builder\Column;
use App\Hr\Reports\Builder\Dataset;
use App\Hr\Reports\Builder\ReportDefinition;
use App\Hr\Reports\Builder\ReportResult;
use App\Hr\Reports\Builder\ReportRunner;
use App\Hr\Reports\Builder\ReportUnavailable;
use App\Hr\Reports\Builder\SavedReports;
use App\Hr\Reports\Builder\TableFile;
use App\Hr\Reports\EmployeeMaster;
use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\HrCompany;
use App\Models\HrReportFile;
use App\Models\HrSavedReport;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Reports people build on the Reports page: choose a dataset, columns, filters and grouping, see the rows, download
 * them as Excel or CSV, save, share, pin and schedule them, and download the files scheduled runs leave. Everything is
 * checked against the report catalogue and run with the scope of whoever is looking (Audience), never the author's.
 * Anyone who may open the Reports page may build reports: HR and viewers over their part of the group, a manager over
 * their own team.
 */
class ReportBuilderController extends Controller
{
    public function __construct(
        private readonly Catalogue $catalogue,
        private readonly ReportRunner $runner,
        private readonly SavedReports $saved,
        private readonly TableFile $files,
        private readonly AuditLogger $audit,
        private readonly HrScopes $scopes,
    ) {}

    public function index(Request $request): View
    {
        $audience = $this->audience($request);
        $lists = $this->saved->listFor($request->user());

        return view('hr.reports.custom.index', [
            'datasets' => $this->catalogue->for($audience),
            'own' => $lists['own'],
            'shared' => $lists['shared'],
            'files' => HrReportFile::query()->where('owner_id', $request->user()->id)->where('expires_at', '>', now())->latest('id')->limit(30)->get(),
            'labels' => collect($this->catalogue->all())->map(fn (Dataset $dataset): string => $dataset->label()),
        ]);
    }

    public function create(Request $request): View|RedirectResponse
    {
        $audience = $this->audience($request);
        $dataset = $this->catalogue->find((string) $request->query('dataset'));

        if ($dataset === null || ! $audience->opens($dataset)) {
            return redirect()->route('hr.reports.custom.index');
        }

        return view('hr.reports.custom.form', $this->formData($audience, $dataset, ['dataset' => $dataset->key(), 'columns' => $dataset->defaultColumns()]) + ['report' => null]);
    }

    public function preview(Request $request): View
    {
        $audience = $this->audience($request);
        $definition = ReportDefinition::parse($request->query(), $this->catalogue, $audience);
        $result = $this->runner->run($definition, $audience);
        $this->notePay($definition, $result, $audience, 'page');

        return view('hr.reports.custom.result', [
            'report' => null,
            'definition' => $definition,
            'result' => $result,
            'hidden' => self::flatten($definition->toArray()),
            'downloadQuery' => $definition->toArray(),
            'mayShare' => $this->saved->mayShare($request->user()),
            'datasetLabel' => $definition->dataset->label(),
        ] + $this->formData($audience, $definition->dataset, $definition->toArray()));
    }

    public function previewDownload(Request $request, string $format): StreamedResponse
    {
        $audience = $this->audience($request);
        $definition = ReportDefinition::parse($request->query(), $this->catalogue, $audience);

        return $this->streamFile($definition, $audience, $format, $definition->dataset->label());
    }

    public function store(Request $request): RedirectResponse
    {
        $audience = $this->audience($request);
        $input = $this->validateSave($request);
        $definition = ReportDefinition::parse($request->all(), $this->catalogue, $audience);

        try {
            $report = $this->saved->save($definition, $input['name'], (bool) ($input['shared'] ?? false), $request->user());
        } catch (LeaveDenied $denied) {
            return redirect()->route('hr.reports.custom.index')->with('hr_error', $denied->getMessage());
        }

        return redirect()->route('hr.reports.custom.show', $report)->with('hr_status', 'Report saved.');
    }

    public function show(Request $request, HrSavedReport $hrSavedReport): View|RedirectResponse
    {
        $audience = $this->audience($request);
        $this->authorizeOpen($hrSavedReport, $request);

        try {
            $definition = ReportDefinition::parse($hrSavedReport->definition, $this->catalogue, $audience, strict: false);
        } catch (ReportUnavailable $unavailable) {
            return redirect()->route('hr.reports.custom.index')->with('hr_error', '"'.$hrSavedReport->name.'": '.$unavailable->getMessage());
        }

        $result = $this->runner->run($definition, $audience);
        $this->notePay($definition, $result, $audience, 'page');

        return view('hr.reports.custom.result', [
            'report' => $hrSavedReport,
            'definition' => $definition,
            'result' => $result,
            'hidden' => [],
            'downloadQuery' => [],
            'mayShare' => $this->saved->mayShare($request->user()),
            'datasetLabel' => $definition->dataset->label(),
        ] + $this->formData($audience, $definition->dataset, $definition->toArray()));
    }

    public function edit(Request $request, HrSavedReport $hrSavedReport): View|RedirectResponse
    {
        $audience = $this->audience($request);
        $this->authorizeOwn($hrSavedReport, $request);

        try {
            $definition = ReportDefinition::parse($hrSavedReport->definition, $this->catalogue, $audience, strict: false);
        } catch (ReportUnavailable $unavailable) {
            return redirect()->route('hr.reports.custom.index')->with('hr_error', $unavailable->getMessage());
        }

        return view('hr.reports.custom.form', $this->formData($audience, $definition->dataset, $definition->toArray()) + [
            'report' => $hrSavedReport,
            'mayShare' => $this->saved->mayShare($request->user()),
        ]);
    }

    public function update(Request $request, HrSavedReport $hrSavedReport): RedirectResponse
    {
        $audience = $this->audience($request);
        $this->authorizeOwn($hrSavedReport, $request);
        $input = $this->validateSave($request);
        $definition = ReportDefinition::parse($request->all(), $this->catalogue, $audience);
        $this->saved->update($hrSavedReport, $definition, $input['name'], (bool) ($input['shared'] ?? false), $request->user());

        return redirect()->route('hr.reports.custom.show', $hrSavedReport)->with('hr_status', 'Report saved.');
    }

    public function duplicate(Request $request, HrSavedReport $hrSavedReport): RedirectResponse
    {
        $this->audience($request);
        $this->authorizeOpen($hrSavedReport, $request);

        try {
            $copy = $this->saved->duplicate($hrSavedReport, $request->user());
        } catch (LeaveDenied $denied) {
            return redirect()->route('hr.reports.custom.index')->with('hr_error', $denied->getMessage());
        }

        return redirect()->route('hr.reports.custom.edit', $copy)->with('hr_status', 'A copy is saved as your own report. Rename it here.');
    }

    public function destroy(Request $request, HrSavedReport $hrSavedReport): RedirectResponse
    {
        $this->audience($request);
        $this->authorizeOwn($hrSavedReport, $request);
        $this->saved->delete($hrSavedReport, $request->user());

        return redirect()->route('hr.reports.custom.index')->with('hr_status', 'Report deleted.');
    }

    private function streamFile(ReportDefinition $definition, Audience $audience, string $format, string $name): StreamedResponse
    {
        $result = $this->runner->export($definition, $audience);
        $fileName = Str::slug($name) ?: 'report';

        return $this->files->download($format, $fileName.'-'.$audience->today->toDateString(), [['title' => $name, 'columns' => $result->columns, 'rows' => $result->rows]],
            fn (int $rows) => $this->notePay($definition, $result, $audience, $format, $rows));
    }

    public function savedDownload(Request $request, HrSavedReport $hrSavedReport, string $format): StreamedResponse|RedirectResponse
    {
        $audience = $this->audience($request);
        $this->authorizeOpen($hrSavedReport, $request);

        try {
            $definition = ReportDefinition::parse($hrSavedReport->definition, $this->catalogue, $audience, strict: false);
        } catch (ReportUnavailable $unavailable) {
            return redirect()->route('hr.reports.custom.index')->with('hr_error', $unavailable->getMessage());
        }

        return $this->streamFile($definition, $audience, $format, $hrSavedReport->name);
    }

    public function pin(Request $request, HrSavedReport $hrSavedReport): RedirectResponse
    {
        $this->audience($request);
        $this->authorizeOwn($hrSavedReport, $request);
        $pinned = $request->boolean('pinned');

        try {
            $this->saved->pin($hrSavedReport, $pinned, $request->user());
        } catch (LeaveDenied $denied) {
            return redirect()->route('hr.reports.custom.show', $hrSavedReport)->with('hr_error', $denied->getMessage());
        }

        return redirect()->route('hr.reports.custom.show', $hrSavedReport)->with('hr_status', $pinned ? 'Pinned to your dashboard.' : 'Taken off your dashboard.');
    }

    public function schedule(Request $request, HrSavedReport $hrSavedReport): RedirectResponse
    {
        $audience = $this->audience($request);
        $this->authorizeOwn($hrSavedReport, $request);
        $input = $request->validate([
            'frequency' => ['nullable', Rule::in(array_keys(HrSavedReport::FREQUENCIES))],
            'weekday' => ['nullable', 'integer', 'between:1,7'],
            'month_day' => ['nullable', 'integer', 'between:1,28'],
            'format' => ['nullable', Rule::in(array_keys(TableFile::FORMATS))],
        ]);
        $frequency = $input['frequency'] ?? null;

        try {
            $this->saved->schedule($hrSavedReport, $frequency === null ? null : [
                'frequency' => $frequency,
                'day' => (int) ($frequency === 'weekly' ? ($input['weekday'] ?? 1) : ($input['month_day'] ?? 1)),
                'format' => $input['format'] ?? 'xlsx',
            ], $request->user(), $audience->today);
        } catch (LeaveDenied $denied) {
            return redirect()->route('hr.reports.custom.show', $hrSavedReport)->with('hr_error', $denied->getMessage());
        }

        return redirect()->route('hr.reports.custom.show', $hrSavedReport)
            ->with('hr_status', $frequency === null ? 'The schedule is stopped.' : 'Scheduled: '.strtolower($hrSavedReport->refresh()->scheduleLabel()).'. You will find the file in your bell.');
    }

    /** A file a scheduled run left: its owner only, while they may still run reports and the file is kept. */
    public function file(Request $request, HrReportFile $hrReportFile): BinaryFileResponse
    {
        $audience = $this->audience($request);
        abort_unless($hrReportFile->owner_id === $request->user()->id, 403, 'This file is someone else\'s.');
        abort_if($hrReportFile->hasExpired() || ! Storage::disk(HrReportFile::DISK)->exists($hrReportFile->path), 404, 'This file is no longer kept. Run the report again.');
        abort_unless($audience->canRun(), 403);

        return response()->download(Storage::disk(HrReportFile::DISK)->path($hrReportFile->path), $hrReportFile->downloadName(), [
            'Content-Type' => TableFile::MIME[$hrReportFile->format] ?? 'application/octet-stream',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    private function audience(Request $request): Audience
    {
        $audience = Audience::for($request->user());
        abort_unless($audience->canRun(), 403);

        return $audience;
    }

    private function authorizeOpen(HrSavedReport $report, Request $request): void
    {
        try {
            $this->saved->authorizeOpen($report, $request->user());
        } catch (AuthorizationException $refused) {
            abort(403, $refused->getMessage());
        }
    }

    private function authorizeOwn(HrSavedReport $report, Request $request): void
    {
        try {
            $this->saved->authorizeOwn($report, $request->user());
        } catch (AuthorizationException $refused) {
            abort(403, $refused->getMessage());
        }
    }

    /** @return array{name: string, shared?: bool|string|null} */
    private function validateSave(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'shared' => ['nullable', 'boolean'],
        ], ['name.required' => 'Give the report a name.']);
    }

    /**
     * When pay is in the rows, writes who listed it, how many rows and where, never the amounts (as the employee
     * master does).
     */
    private function notePay(ReportDefinition $definition, ReportResult $result, Audience $audience, string $format, ?int $rows = null): void
    {
        $pay = array_filter($result->columns, fn (Column $column): bool => $column->audience === Column::PAY);

        if ($pay === []) {
            return;
        }

        $this->audit->record(EmployeeMaster::EXPORTED, $audience->actor, 'hr_report', null, null, null, [
            'dataset' => $definition->dataset->key(),
            'columns' => array_keys($pay),
            'rows' => $rows ?? (int) $result->total,
            'format' => $format,
            'shown' => ['pay'],
        ]);
    }

    /**
     * What the builder form needs: the dataset's columns the person may see and the lists to choose from.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function formData(Audience $audience, Dataset $dataset, array $values): array
    {
        $columns = $this->catalogue->columnsFor($dataset, $audience);
        $companies = $audience->readsHr
            ? $this->scopes->companiesFor($audience->actor, managedOnly: false)
            : HrCompany::query()->orderBy('name')->get();
        $allColumns = $dataset->columns($audience);

        return [
            'dataset' => $dataset,
            'columns' => $columns,
            'values' => $values + ['conditions' => []],
            'companies' => $companies,
            'countries' => $companies->pluck('country')->unique()->sort()->values(),
            'departments' => Department::query()->orderBy('name')->pluck('name', 'id'),
            'statuses' => $dataset->statusColumn() === null ? [] : ($allColumns[$dataset->statusColumn()]->options ?? []),
            'dateLabel' => $dataset->dateColumn() === null ? null : ($allColumns[$dataset->dateColumn()]->label ?? null),
            'years' => range($audience->today->year + 1, $audience->today->year - 4),
            'operators' => self::OPERATORS,
            'groupable' => array_filter($columns, fn (Column $column): bool => $column->isGroupable()),
            'measurable' => array_filter($columns, fn (Column $column): bool => $column->type === Column::NUMBER),
        ];
    }

    /** Every comparison a condition may use; each column accepts only those that fit it. */
    public const OPERATORS = [
        'contains' => 'contains',
        'eq' => 'is / on',
        'ne' => 'is not',
        'gt' => 'more than / after',
        'gte' => 'at least / on or after',
        'lt' => 'less than / before',
        'lte' => 'at most / on or before',
        'empty' => 'is empty',
        'filled' => 'is filled in',
        'yes' => 'is yes',
        'no' => 'is no',
    ];

    /**
     * A definition as form field names and values, for the hidden inputs of the save form.
     *
     * @param  array<string, mixed>  $values
     * @return list<array{0: string, 1: string}>
     */
    public static function flatten(array $values, string $prefix = ''): array
    {
        $fields = [];

        foreach ($values as $key => $value) {
            $name = $prefix === '' ? (string) $key : $prefix.'['.$key.']';

            if (is_array($value)) {
                array_push($fields, ...self::flatten($value, $name));
            } elseif ($value !== null) {
                $fields[] = [$name, is_bool($value) ? ($value ? '1' : '0') : (string) $value];
            }
        }

        return $fields;
    }

    /**
     * @param  Collection<int, HrCompany>  $companies
     */
    public static function companyLabel(HrCompany $company, Collection $companies): string
    {
        $parent = $company->parent_id === null ? null : $companies->firstWhere('id', $company->parent_id);

        return $parent === null ? $company->name : $parent->name.' › '.$company->name;
    }
}
