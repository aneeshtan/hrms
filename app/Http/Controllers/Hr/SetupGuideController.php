<?php

namespace App\Http\Controllers\Hr;

use App\Audit\AuditLogger;
use App\Hr\DocumentKinds;
use App\Hr\HrAccess;
use App\Hr\HrSections;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\Setup\SetupGuide;
use App\Http\Controllers\Controller;
use App\Models\HrDocumentKind;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The setup guide that takes HR and administrators through setting HR Centre up, one step at a time: a tool for HR for
 * the whole group. The same page keeps the kinds of document HR records, for everywhere or for one country.
 */
class SetupGuideController extends Controller
{
    public function __construct(
        private readonly SetupGuide $guide,
        private readonly HrAccess $access,
        private readonly DocumentKinds $kinds,
    ) {}

    /**
     * The guide for group HR; for HR of part of the group, only the kinds of document of the countries they look
     * after, since the guide's steps set up the whole group.
     */
    public function index(Request $request): View
    {
        Gate::authorize(HrAccess::PERMISSION);
        $request->session()->forget(SetupGuide::SESSION);
        $user = $request->user();
        $kinds = [
            'documentKinds' => $this->kinds->all(),
            'kindCountries' => $this->kinds->countriesFor($user),
            'mayKeepGlobalKinds' => $this->kinds->canManage($user, null),
        ];

        if (! $this->access->managesGroup($user)) {
            return view('hr.setup.index', ['guide' => false, 'canDo' => fn (string $key): bool => false] + $kinds);
        }

        $steps = $this->guide->steps();
        $asked = $request->query('step');
        $next = $this->guide->next($steps, $user);

        return view('hr.setup.index', [
            'guide' => true,
            'steps' => $steps,
            'next' => $next,
            'step' => is_string($asked) && $steps->has($asked) ? $steps[$asked] : $next,
            'canDo' => fn (string $key): bool => $this->guide->canDo($user, $key),
        ] + $kinds);
    }

    /** Adds a kind of document, for everywhere (group HR) or for one country (HR for that whole country). */
    public function storeDocumentKind(Request $request): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $input = $request->validate([
            'label' => ['required', 'string', 'max:80'],
            'country' => ['nullable', 'string', 'alpha', 'size:2'],
            'alert_days' => ['required', 'integer', 'min:1', 'max:365'],
            'is_mandatory' => ['nullable', 'boolean'],
        ]);

        try {
            $kind = $this->kinds->add($input, $request->user());
        } catch (AuthorizationException $refused) {
            abort(403, $refused->getMessage());
        } catch (LeaveDenied $denied) {
            return redirect()->to(route('hr.setup.index').'#document-kinds')->with('hr_error', $denied->getMessage());
        }

        return redirect()->to(route('hr.setup.index').'#document-kinds')->with('hr_status', $kind->label.' is added.');
    }

    public function updateDocumentKind(Request $request, HrDocumentKind $hrDocumentKind): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $input = $request->validate([
            'label' => ['required', 'string', 'max:80'],
            'alert_days' => ['required', 'integer', 'min:1', 'max:365'],
            'is_mandatory' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        try {
            $this->kinds->update($hrDocumentKind, $input, $request->user());
        } catch (AuthorizationException $refused) {
            abort(403, $refused->getMessage());
        }

        return redirect()->to(route('hr.setup.index').'#document-kinds')->with('hr_status', $hrDocumentKind->label.' is saved.');
    }

    /** Opens the page where a step is done, and remembers the step so that page can lead back to the guide. */
    /** HR for the whole group turns the optional sections of HR Centre on and off. */
    public function saveSections(Request $request, HrSections $sections): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        abort_unless($sections->canChange($request->user()), 403);
        $on = $request->validate(['on' => ['nullable', 'array'], 'on.*' => ['string', Rule::in(array_keys(HrSections::SECTIONS))]])['on'] ?? [];
        $sections->save(array_values($on), $request->user());

        return redirect()->to(route('hr.setup.index').'#sections')->with('hr_status', 'The sections in use are saved.');
    }

    public function go(Request $request, string $step): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->access->authorizeGroup($request->user());
        abort_unless($this->guide->has($step), 404);
        $request->session()->put(SetupGuide::SESSION, $step);

        return redirect()->to($this->guide->url($step));
    }

    public function mark(Request $request, string $step): RedirectResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->access->authorizeGroup($request->user());
        abort_unless($this->guide->has($step), 404);
        $state = $request->validate(['state' => ['required', Rule::in([SetupGuide::DONE, SetupGuide::SKIPPED, SetupGuide::OPEN])]])['state'];

        try {
            $this->guide->mark($step, $state, $request->user());
        } catch (LeaveDenied $denied) {
            return redirect()->route('hr.setup.index', ['step' => $step])->with('hr_error', $denied->getMessage());
        }

        $title = $this->guide->label($step)['title'];

        return $state === SetupGuide::OPEN
            ? redirect()->route('hr.setup.index', ['step' => $step])
            : redirect()->route('hr.setup.index')->with('hr_status', $title.($state === SetupGuide::DONE ? ': marked done.' : ': skipped for now.'));
    }

    /** The staff list with everyone already in it, to fill in and upload. */
    public function staffList(Request $request, AuditLogger $audit): StreamedResponse
    {
        Gate::authorize(HrAccess::PERMISSION);
        $this->access->authorizeGroup($request->user());
        $csv = $this->guide->staffList($request->user());
        $audit->record('hr_staff_list_exported', $request->user(), 'hr_setup_guide', SetupGuide::SETTING);

        return response()->streamDownload(function () use ($csv): void {
            echo $csv;
        }, 'staff-list-'.LeaveDesk::today()->toDateString().'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
