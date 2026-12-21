<?php

namespace App\Http\Controllers\Hr;

use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\Letters;
use App\Hr\LetterType;
use App\Http\Controllers\Controller;
use App\Models\HrLetter;
use App\Models\User;
use App\Team\Departments;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/** HR letters: a person asks for one, HR issues or declines it, and the issued letter is downloaded as a PDF. */
class LetterController extends Controller
{
    public function __construct(
        private readonly Letters $letters,
        private readonly HrAccess $access,
    ) {}

    /** A person asks for their own letter; HR may raise one for anyone on staff. */
    public function store(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'type' => ['required', Rule::enum(LetterType::class)],
            'addressed_to' => ['nullable', 'string', 'max:160'],
            'purpose' => ['nullable', 'string', 'max:300'],
            'member' => ['nullable', 'integer'],
        ]);

        $person = $request->user();

        if (! empty($input['member']) && (int) $input['member'] !== $person->id) {
            Gate::authorize(HrAccess::PERMISSION);
            $person = Departments::staff(User::query())->findOrFail((int) $input['member']);
            $this->access->authorizePerson($request->user(), $person);
        }

        $letter = $this->letters->request($person, $input, $request->user());

        return $this->back($person->id === $request->user()->id ? 'my-letters' : 'letters')
            ->with('hr_status', 'The '.lcfirst($letter->type->label()).' is with HR. You are told in the bell when it is ready.');
    }

    public function update(Request $request, HrLetter $letter): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate([
            'action' => ['required', Rule::in(['issue', 'decline'])],
            'body' => ['nullable', 'string', 'max:5000', 'required_if:action,issue'],
            'note' => ['nullable', 'string', 'max:200', 'required_if:action,decline'],
        ], ['note.required_if' => 'Say why the letter is declined.']);

        try {
            $input['action'] === 'issue'
                ? $this->letters->issue($letter, (string) $input['body'], $request->user())
                : $this->letters->decline($letter, (string) $input['note'], $request->user());
        } catch (LeaveDenied $denied) {
            return $this->back('letters')->with('hr_error', $denied->getMessage())->withInput();
        }

        return $this->back('letters')->with('hr_status', $input['action'] === 'issue'
            ? 'Letter '.$letter->reference.' is issued and '.$letter->user?->name.' is told.'
            : 'The letter is declined and '.$letter->user?->name.' is told.');
    }

    public function pdf(Request $request, HrLetter $letter): Response
    {
        abort_unless($this->letters->canDownload($request->user(), $letter), 403);

        return response($this->letters->pdf($letter), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$letter->reference.'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** HR checks a verification code someone outside has read out or sent. */
    public function verify(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);

        $input = $request->validate(['code' => ['required', 'string', 'max:40']]);
        $letter = $this->letters->verify($input['code']);

        if ($letter !== null && ! $this->access->managesGroup($request->user()) && ($letter->user === null || ! $this->access->managesPerson($request->user(), $letter->user))) {
            return $this->back('letters')->with('hr_verified', ['genuine' => true, 'text' => 'That code is on a genuine letter, for someone the HR of another part of the group looks after. Ask them for the details.']);
        }

        return $this->back('letters')->with('hr_verified', $letter === null
            ? ['genuine' => false, 'text' => 'No issued letter has that code. The letter is not one of ours, or the code was misread.']
            : ['genuine' => true, 'text' => 'Genuine: '.$letter->type->label().' '.$letter->reference.' for '.$letter->user?->name.', issued on '.$letter->issued_at->format('j M Y').' by '.($letter->decider?->name ?? 'HR').'.']);
    }

    private function back(string $anchor): RedirectResponse
    {
        return redirect()->to(route('hr.index').'#'.$anchor);
    }
}
