<?php

namespace App\Http\Controllers\Hr;

use App\Documents\InvalidDocument;
use App\Hr\DocumentKind;
use App\Hr\DocumentSubmissions;
use App\Hr\HrAccess;
use App\Http\Controllers\Controller;
use App\Models\HrDocumentSubmission;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Staff documents people send in themselves from HR Centre → My documents, and HR's check of each one. Anyone on staff
 * sends their own; approving or declining needs Manage HR.
 */
class DocumentSubmissionController extends Controller
{
    public function __construct(private readonly DocumentSubmissions $submissions) {}

    public function store(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'kind' => ['required', Rule::enum(DocumentKind::class)],
            'number' => ['nullable', 'string', 'max:60'],
            'expires_on' => ['nullable', 'date', 'after_or_equal:today'],
            'scan' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:'.(int) ceil(config('hr.documents.max_bytes') / 1024)],
        ], [
            'scan.required' => 'Attach a scan or a clear photo of the document.',
            'expires_on.after_or_equal' => 'That date has already passed. Enter the expiry date printed on the new document.',
        ]);

        $fromStart = $request->input('back') === 'welcome';

        try {
            $submission = $this->submissions->submit($request->user(), $input, $request->file('scan'));
        } catch (InvalidDocument $invalid) {
            return redirect()->to($fromStart ? route('hr.welcome', ['step' => 'documents']) : route('hr.index').'#documents')->with('hr_error', 'The scan was not kept: '.$invalid->getMessage());
        }

        if ($fromStart) {
            return redirect()->route('hr.welcome', ['step' => 'documents'])->with('hr_status', 'Your '.lcfirst($submission->kind->label()).' is sent to HR. Send the next one, or carry on.');
        }

        return $this->back('Your '.lcfirst($submission->kind->label()).' is sent to HR. It goes on your file once they have checked it.', 'documents');
    }

    public function withdraw(Request $request, HrDocumentSubmission $submission): RedirectResponse
    {
        abort_unless($submission->user_id === $request->user()->id, 404);

        try {
            $this->submissions->withdraw($submission, $request->user());
        } catch (InvalidArgumentException $refused) {
            return redirect()->to(route('hr.index').'#documents')->with('hr_error', $refused->getMessage());
        }

        return $this->back('The copy you sent is taken back.', 'documents');
    }

    public function decide(Request $request, HrDocumentSubmission $submission): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'decline'])],
            'number' => ['nullable', 'string', 'max:60'],
            'expires_on' => ['nullable', 'date'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            if ($input['decision'] === 'approve') {
                $this->submissions->approve($submission, $request->user(), ['number' => $input['number'] ?? null, 'expires_on' => $input['expires_on'] ?? null]);
            } else {
                $this->submissions->decline($submission, $request->user(), (string) ($input['reason'] ?? ''));
            }
        } catch (InvalidArgumentException $refused) {
            return redirect()->to(route('hr.index').'#document-checks')->with('hr_error', $refused->getMessage());
        }

        $name = $submission->user?->name ?? 'The person';
        $label = lcfirst($submission->kind->label());

        return $this->back($input['decision'] === 'approve' ? $name.'\'s '.$label.' is filed.' : $name.' is told the '.$label.' was not accepted.', 'document-checks');
    }

    private function back(string $message, string $anchor): RedirectResponse
    {
        return redirect()->to(route('hr.index').'#'.$anchor)->with('hr_status', $message);
    }
}
