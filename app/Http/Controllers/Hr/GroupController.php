<?php

namespace App\Http\Controllers\Hr;

use App\Audit\AuditLogger;
use App\Hr\HrAccess;
use App\Hr\LeaveDesk;
use App\Hr\Links\GroupFigures;
use App\Hr\Payroll\PayAccess;
use App\Hr\Reports\Builder\Column;
use App\Hr\Reports\Builder\TableFile;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The Group page of a head office (App\Hr\Links\GroupFigures): HR for the whole group and administrators only, and only
 * once a subsidiary is linked. Pay shows only to people who see pay for the whole group, and only for links where both
 * installs agreed. Everything from a subsidiary is read-only here. The directory downloads for Excel or as CSV.
 */
class GroupController extends Controller
{
    public function __construct(
        private readonly GroupFigures $group,
        private readonly HrAccess $access,
        private readonly PayAccess $payAccess,
    ) {}

    public function index(Request $request): View
    {
        $actor = $this->authorize($request);
        $today = LeaveDesk::today();
        $filters = $this->filters($request);
        $movement = $this->group->movement($today);

        return view('hr.group.index', [
            'today' => $today,
            'movement' => $movement,
            'byInstall' => array_map(fn (array $row): array => ['label' => $row['name'], 'value' => $row['headcount']], $movement['installs']),
            'directory' => $this->group->directory($filters, (int) $request->query('page', '1'))->withQueryString(),
            'filters' => $filters,
            'installs' => $this->group->installs(),
            'companies' => $this->group->companyChoices(),
            'leave' => $this->group->leaveAndAttendance($today),
            'pay' => $this->payAccess->scope($actor)->isAll() ? $this->group->pay($today) : null,
        ]);
    }

    public function download(Request $request, string $format, TableFile $files, AuditLogger $audit): StreamedResponse
    {
        $actor = $this->authorize($request);
        $filters = $this->filters($request);
        $text = fn (string $key, string $label, int $width = 24): Column => new Column($key, $label, Column::TEXT, width: $width);
        $columns = [
            'install' => $text('install', 'Install'),
            'name' => $text('name', 'Name', 28),
            'work_email' => $text('work_email', 'Work email', 30),
            'job_title' => $text('job_title', 'Job title'),
            'company' => $text('company', 'Company'),
            'department' => $text('department', 'Department'),
            'joined_on' => new Column('joined_on', 'Joined on', Column::DATE, width: 12),
            'status' => $text('status', 'Status', 10),
        ];

        return $files->download($format, 'group-directory-'.LeaveDesk::today()->toDateString(), [['title' => 'Group directory', 'columns' => $columns, 'rows' => $this->group->directoryRows($filters)]],
            fn (int $count) => $audit->record('hr_group_directory_exported', $actor, 'hr_group', null, null, ['rows' => $count, 'format' => $format] + array_filter($filters)));
    }

    /** @return array{q: string|null, install: string|null, company: string|null} */
    private function filters(Request $request): array
    {
        $input = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'install' => ['nullable', 'string', 'max:20', 'regex:/^(here|\d+)$/'],
            'company' => ['nullable', 'string', 'max:90', 'regex:/^(here|\d+):[A-Za-z0-9._:\-]+$/'],
        ]);

        return ['q' => $input['q'] ?? null, 'install' => $input['install'] ?? null, 'company' => $input['company'] ?? null];
    }

    private function authorize(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $this->access->managesGroup($user), 403, 'The Group page is for HR for the whole group and administrators.');
        abort_if($this->group->links()->isEmpty(), 404);

        return $user;
    }
}
