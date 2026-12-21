<?php

namespace App\Http\Controllers\Hr;

use App\Hr\DocumentKind;
use App\Hr\DocumentUpload\BulkDocuments;
use App\Hr\HrAccess;
use App\Hr\LeaveDesk;
use App\Http\Controllers\Controller;
use App\Models\HrDocumentUpload;
use App\Models\User;
use App\Team\Departments;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Staff documents uploaded many at a time: HR drops in the scans, checks whose each one is on a review table, then
 * files them on the employee records. Manage HR only.
 */
class DocumentUploadController extends Controller
{
    public function __construct(
        private readonly BulkDocuments $bulk,
        private readonly HrAccess $access,
    ) {}

    public function index(Request $request): View
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->bulk->prune();

        return view('hr.document-upload.index', [
            'uploads' => $this->bulk->staged($request->user()),
            'people' => $this->access->managed($request->user())->constrainUsers(Departments::staff(User::query()))->with('employeeProfile:id,user_id,employee_no')->orderBy('name')->get(['id', 'name', 'email']),
            'today' => LeaveDesk::today(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->bulk->prune();

        $request->validate([
            'files' => ['required', 'array', 'max:'.BulkDocuments::MAX_FILES],
            'files.*' => ['required', 'file'],
        ], [
            'files.required' => 'Choose the files to upload.',
            'files.max' => 'Upload at most '.BulkDocuments::MAX_FILES.' files at a time.',
        ]);

        $result = $this->bulk->stage(array_values($request->file('files')), $request->user());
        $status = $result['staged'] === 1 ? '1 file is ready to check below.' : $result['staged'].' files are ready to check below.';

        return redirect()->route('hr.document-upload.index')
            ->with('hr_status', $status)
            ->with('hr_refused', $result['refused']);
    }

    /** Files every complete row on the review table; the rest stay with a note. */
    public function update(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate([
            'rows' => ['required', 'array'],
            'rows.*.user_id' => ['nullable', 'integer'],
            'rows.*.kind' => ['required', Rule::enum(DocumentKind::class)],
            'rows.*.expires_on' => ['nullable', 'date_format:Y-m-d'],
            'rows.*.number' => ['nullable', 'string', 'max:60'],
        ]);

        $result = $this->bulk->file($input['rows'], $request->user());

        return redirect()->route('hr.document-upload.index')
            ->with('hr_status', $result['filed'].' filed, '.$result['left'].' left.');
    }

    public function destroy(Request $request, HrDocumentUpload $upload): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        abort_unless($upload->uploaded_by === $request->user()->id, 404);

        $this->bulk->discard($upload, $request->user());

        return redirect()->route('hr.document-upload.index')->with('hr_status', 'The file is discarded.');
    }
}
