<?php

namespace App\Http\Controllers\Hr;

use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\LeaveImport\PastLeave;
use App\Http\Controllers\Controller;
use App\Models\HrLeaveImport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Past leave import: HR loads the leave people took before HRMS kept it, from one CSV file, checked first and
 * then saved as a whole. Everything here needs Manage HR; HR scoped to a country or company import and undo only the
 * leave of the people they look after (App\Hr\LeaveImport\PastLeave).
 */
class LeaveImportController extends Controller
{
    /** How long a checked file is kept, in minutes, waiting for HR to save it. */
    private const CHECKED_FILE_MINUTES = 20;

    public function __construct(private readonly PastLeave $pastLeave) {}

    public function index(Request $request): View
    {
        Gate::authorize(HrAccess::PERMISSION);

        return $this->page($request, null, null);
    }

    /** The empty CSV file for HR to fill in. The address has no file extension, so the request reaches the application. */
    public function template(): StreamedResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $csv = $this->pastLeave->template();

        return response()->streamDownload(function () use ($csv): void {
            echo $csv;
        }, 'past-leave.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Step 1: checks the file and lists every row with its days and problems. Nothing is saved. When no row has a
     * problem, the rows are kept encrypted for a few minutes so HR can save them without uploading again.
     */
    public function check(Request $request): View|RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $request->validate([
            'file' => ['required', 'file', 'max:2048', 'extensions:csv,txt'],
        ], [
            'file.extensions' => 'Upload a CSV file. In Excel, use Save as and choose CSV UTF-8.',
            'file.max' => 'The file is larger than 2 MB. Split it into smaller files.',
        ]);

        try {
            $rows = $this->pastLeave->read((string) $request->file('file')->get());
            $checked = $this->pastLeave->check($rows, $request->user());
        } catch (LeaveDenied $denied) {
            return redirect()->route('hr.leave-import.index')->with('hr_error', $denied->getMessage());
        }

        $token = null;

        if ($checked['with_errors'] === 0) {
            $token = Str::random(40);
            Cache::put(
                $this->cacheKey($request, $token),
                Crypt::encryptString((string) json_encode(['rows' => $rows, 'file_name' => $request->file('file')->getClientOriginalName()])),
                now()->addMinutes(self::CHECKED_FILE_MINUTES),
            );
        }

        return $this->page($request, $checked, $token);
    }

    /**
     * Step 2: checks the same rows again and saves them all, or none when a row has a problem. Saving runs under a
     * lock with the full check inside it, so a second save of the same file finds the first one's leave and stops.
     */
    public function save(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $input = $request->validate(['token' => ['required', 'string', 'size:40', 'alpha_num']]);
        $kept = Cache::pull($this->cacheKey($request, $input['token']));

        if (! is_string($kept)) {
            return redirect()->route('hr.leave-import.index')->with('hr_error', 'The checked file is no longer held: it is kept for '.self::CHECKED_FILE_MINUTES.' minutes and saved once. Upload it again.');
        }

        /** @var array{rows: list<array{row: int, cells: array<string, string>}>, file_name: string|null} $file */
        $file = json_decode(Crypt::decryptString($kept), true);

        try {
            $import = $this->pastLeave->save($file['rows'], $request->user(), $file['file_name'] ?? null);
        } catch (LeaveDenied $denied) {
            return redirect()->route('hr.leave-import.index')->with('hr_error', $denied->getMessage());
        }

        return redirect()->route('hr.leave-import.index')->with('hr_status', 'Imported '.$import->requests.' leave '.Str::plural('request', $import->requests)
            .' for '.$import->people.' '.($import->people === 1 ? 'person' : 'people').', '.LeaveDesk::days($import->days).' in all. They count as approved leave from now on; nobody was notified.');
    }

    /** Cancels every request of one import that is still approved. */
    public function undo(Request $request, HrLeaveImport $hrLeaveImport): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        try {
            $undone = $this->pastLeave->undo($hrLeaveImport, $request->user());
        } catch (LeaveDenied $denied) {
            return redirect()->route('hr.leave-import.index')->with('hr_error', $denied->getMessage());
        }

        return redirect()->route('hr.leave-import.index')
            ->with('hr_status', 'The import is undone: '.$undone['cancelled'].' leave '.Str::plural('request', $undone['cancelled']).' cancelled. Nobody was notified.')
            ->with('hr_payroll_warnings', $undone['warnings']);
    }

    /** @param  array<string, mixed>|null  $checked */
    private function page(Request $request, ?array $checked, ?string $token): View
    {
        return view('hr.leave-import.index', [
            'checked' => $checked,
            'token' => $token,
            'keys' => $this->pastLeave->keys(),
            'imports' => $this->pastLeave->recent($request->user()),
            'today' => LeaveDesk::today(),
        ]);
    }

    private function cacheKey(Request $request, string $token): string
    {
        return 'hr-leave-import:'.$request->user()->id.':'.$token;
    }
}
