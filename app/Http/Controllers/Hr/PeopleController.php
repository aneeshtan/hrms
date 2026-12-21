<?php

namespace App\Http\Controllers\Hr;

use App\Hr\Access\HrScopes;
use App\Hr\LeaveDesk;
use App\Hr\People\Directory;
use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\EmployeeProfile;
use App\Models\HrGrade;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The people directory and the person picker behind it. HR opens the directory for the people they look after; a
 * country or general manager reads it for the people their grant covers, without changing anything. The picker
 * offers HR the people they look after, and anyone on staff any colleague by name.
 */
class PeopleController extends Controller
{
    public function __construct(private readonly Directory $directory) {}

    public function index(Request $request, HrScopes $scopes): View
    {
        $actor = $request->user();
        abort_unless($this->directory->canOpen($actor), 403);
        $filters = $this->directory->filters($actor, $request->query());
        $companies = $this->directory->companies($actor);

        return view('hr.people.index', [
            'filters' => $filters,
            'people' => $this->directory->page($actor, $filters),
            'companies' => $companies,
            'countries' => $companies->pluck('country')->unique()->sort()->values(),
            'departments' => Department::query()->orderBy('name')->pluck('name', 'id'),
            'grades' => HrGrade::query()->orderBy('sort_order')->orderBy('code')->get(['id', 'code', 'name']),
            'employmentTypes' => EmployeeProfile::EMPLOYMENT_TYPES,
            'manager' => $filters['manager_id'] ? $this->managerName($actor, $filters['manager_id']) : null,
            'canEdit' => $scopes->isHr($actor),
            'wholeGroup' => $this->directory->scopeFor($actor)->isAll(),
            'today' => LeaveDesk::today(),
        ]);
    }

    /** The filtered list as a CSV file, read a chunk at a time. No pay or private details. */
    public function export(Request $request): StreamedResponse
    {
        $actor = $request->user();
        abort_unless($this->directory->canOpen($actor), 403);
        $filters = $this->directory->filters($actor, $request->query());
        $people = $this->directory->each($actor, $filters);

        return response()->streamDownload(function () use ($people): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, Directory::csvHeading(), escape: '');

            foreach ($people as $person) {
                fputcsv($out, array_map(self::safeCell(...), Directory::csvLine($person)), escape: '');
            }

            fclose($out);
        }, 'people-'.LeaveDesk::today()->toDateString().'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store, private']);
    }

    /** Up to twenty people for the person picker, as JSON. */
    public function search(Request $request): JsonResponse
    {
        $scope = in_array($request->query('scope'), Directory::PICKER_SCOPES, true) ? $request->query('scope') : 'managed';
        $text = is_string($request->query('q')) ? $request->query('q') : '';

        return response()->json(['people' => $this->directory->search($request->user(), $text, $scope)]);
    }

    /** A cell a spreadsheet would read as a formula is kept as text. */
    private static function safeCell(string $value): string
    {
        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }

    /**
     * The name of the manager the list is filtered by, only when the person may see them: someone in their reach, or
     * the manager of someone in it. Any other id is shown as an unnamed manager.
     */
    private function managerName(User $actor, int $managerId): ?string
    {
        $scope = $this->directory->scopeFor($actor);
        $known = $scope->constrainUsers(User::query())->whereKey($managerId)->exists()
            || $scope->constrainUsers(User::query())->where('reports_to_id', $managerId)->exists();

        return $known ? User::query()->whereKey($managerId)->value('name') : null;
    }
}
