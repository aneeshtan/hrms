<?php

namespace App\Http\Controllers\Hr;

use App\Hr\Access\HrScopes;
use App\Hr\Attendance\AttendanceFileImport;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Http\Controllers\Controller;
use App\Models\HrAttendanceImport;
use App\Models\HrCompany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * An attendance file in any layout, a part of the Attendance page for HR. HR choose the company and the columns, see
 * a preview with each row's errors, then save it. The file waits between the preview and the saving for half an
 * hour, for the HR person who sent it only.
 */
class AttendanceFileImportController extends Controller
{
    /** How long a previewed file waits to be saved, in seconds. */
    public const KEEP_FOR = 1800;

    public function __construct(
        private readonly AttendanceFileImport $files,
        private readonly HrScopes $scopes,
        private readonly HrAccess $access,
    ) {}

    public function show(Request $request): View
    {
        Gate::authorize(HrAccess::PERMISSION);
        $viewer = $request->user();
        $companies = $this->scopes->companiesFor($viewer);
        abort_if($companies->isEmpty(), 403);
        $companyId = (int) $request->query('company') ?: $companies->first()->id;
        $company = $companies->firstWhere('id', $companyId) ?? abort(403);
        $token = (string) $request->query('preview');
        $waiting = $token === '' ? null : Cache::get(self::key($viewer->id, $token));

        return view('hr.attendance.file-import', [
            'companies' => $companies,
            'company' => $company,
            'mapping' => $waiting['mapping'] ?? $this->files->mappingFor($company->id),
            'preview' => $waiting === null ? null : $this->files->preview($company, $waiting['contents'], $waiting['mapping'], $viewer),
            'token' => $waiting === null ? null : $token,
            'fileName' => $waiting['file_name'] ?? null,
            'recent' => HrAttendanceImport::query()->where('source', HrAttendanceImport::FILE)->where('user_id', $viewer->id)->latest('id')->limit(5)->get(),
        ]);
    }

    public function preview(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $input = $request->validate([
            'company_id' => ['required', 'integer', Rule::exists('hr_companies', 'id')],
            'file' => ['required', 'file', 'max:2048', 'extensions:csv,txt'],
            'mapping' => ['required', 'array'],
            'mapping.*' => ['nullable', 'string', 'max:60'],
        ], ['file.extensions' => 'Upload the attendance file as CSV.']);
        $company = HrCompany::query()->findOrFail((int) $input['company_id']);
        $this->access->authorizeCompany($request->user(), $company);
        $contents = (string) file_get_contents((string) $request->file('file')->getRealPath());

        try {
            $this->files->preview($company, $contents, $input['mapping'], $request->user());
        } catch (LeaveDenied $denied) {
            return redirect()->to(route('hr.attendance.file-import', ['company' => $company->id]))->with('hr_error', $denied->getMessage());
        }

        $this->files->saveMapping($company, $input['mapping'], $request->user());
        $token = Str::random(32);
        Cache::put(self::key($request->user()->id, $token), [
            'company_id' => $company->id,
            'mapping' => $this->files->mappingFor($company->id),
            'contents' => $contents,
            'file_name' => $request->file('file')->getClientOriginalName(),
        ], self::KEEP_FOR);

        return redirect()->to(route('hr.attendance.file-import', ['company' => $company->id, 'preview' => $token]).'#preview');
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $input = $request->validate(['token' => ['required', 'string', 'size:32']]);
        $waiting = Cache::pull(self::key($request->user()->id, $input['token']));

        if ($waiting === null) {
            return redirect()->to(route('hr.attendance.file-import'))->with('hr_error', 'The preview has expired. Upload the file again.');
        }

        $company = HrCompany::query()->findOrFail((int) $waiting['company_id']);

        try {
            $import = $this->files->save($company, $waiting['contents'], $waiting['file_name'], $waiting['mapping'], $request->user());
        } catch (LeaveDenied $denied) {
            return redirect()->to(route('hr.attendance.file-import', ['company' => $company->id]))->with('hr_error', $denied->getMessage());
        }

        return redirect()->to(route('hr.attendance.file-import', ['company' => $company->id]))->with('hr_status',
            'The file is saved: '.$import->rows_created.' days added, '.$import->rows_updated.' changed, '.$import->rows_unchanged.' unchanged, '.$import->rows_rejected.' rows not read.');
    }

    private static function key(int $userId, string $token): string
    {
        return 'hr_attendance_file:'.$userId.':'.$token;
    }
}
