<?php

namespace App\Http\Controllers\Edition;

use App\Audit\AuditLogger;
use App\Branding\Branding;
use App\Edition\AuditTrail;
use App\Edition\SecurityControls;
use App\Hr\HrAccess;
use App\Hr\People\PersonDataExport;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The Security and data page: the controls of this install read from its configuration
 * (SecurityControls), its audit log (AuditTrail), a controls summary to hand to a client's security reviewer, and a
 * copy of one person's HR records for their request to see their data (PersonDataExport). Administrators and HR for
 * the whole group only. Nothing here changes a setting; nothing here claims a
 * certification.
 */
class SecurityController extends Controller
{
    public function __construct(
        private readonly HrAccess $access,
        private readonly SecurityControls $controls,
        private readonly AuditTrail $trail,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): View
    {
        $this->authorizeGroup($request);

        return view('edition.security.index', $this->controlValues($request) + [
            'recent' => $this->trail->query($this->filters([]))->limit(10)->get(),
        ]);
    }

    public function audit(Request $request): View
    {
        $this->authorizeGroup($request);
        $filters = $this->filters($request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'who' => ['nullable', 'string', 'max:120'],
            'action' => ['nullable', 'string', 'max:100'],
        ]));

        return view('edition.security.audit', [
            'entries' => $this->trail->query($filters)->paginate(AuditTrail::PER_PAGE)->withQueryString(),
            'filters' => $filters,
            'actions' => $this->trail->actions(),
            'showsValues' => $this->trail->showsValues($request->user()),
            'trail' => $this->trail,
        ]);
    }

    public function exportAudit(Request $request): StreamedResponse
    {
        $this->authorizeGroup($request);
        $filters = $this->filters($request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'who' => ['nullable', 'string', 'max:120'],
            'action' => ['nullable', 'string', 'max:100'],
        ]));

        $csv = $this->trail->csv($filters, $request->user());
        $this->audit->record('hr_audit_log_exported', $request->user(), context: ['filters' => array_filter($filters), 'values' => $this->trail->showsValues($request->user())]);

        return response()->streamDownload(function () use ($csv): void {
            echo $csv;
        }, 'audit-log-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store, private']);
    }

    public function summary(Request $request): View
    {
        $this->authorizeGroup($request);

        return view('edition.security.summary', $this->controlValues($request) + ['download' => false]);
    }

    public function downloadSummary(Request $request, Branding $brand): Response
    {
        $this->authorizeGroup($request);
        $html = view('edition.security.summary', $this->controlValues($request) + ['download' => true])->render();
        $this->audit->record('hr_controls_summary_downloaded', $request->user());

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="controls-summary-'.(Str::slug($brand->organisationName()) ?: 'install').'-'.now()->format('Y-m-d').'.html"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    public function exportPerson(Request $request, PersonDataExport $export): Response|RedirectResponse
    {
        $this->authorizeGroup($request);
        $email = Str::lower(trim((string) $request->validate(['email' => ['required', 'email', 'max:255']])['email']));
        $person = User::query()->where('email', $email)->first();

        if ($person === null || ($person->role?->isMachine() ?? false)) {
            return redirect()->route('hr.security.index')->withErrors(['email' => 'Nobody on staff uses that email.'])->withInput()->withFragment('person-data');
        }

        $data = $export->export($person, $request->user());

        return response((string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 200, [
            'Content-Type' => 'application/json; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="person-data-'.$person->id.'-'.now()->format('Y-m-d').'.json"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /** @return array<string, mixed> */
    private function controlValues(Request $request): array
    {
        return [
            'signIn' => $this->controls->signIn($request),
            'encryption' => $this->controls->encryption(),
            'hosting' => $this->controls->hosting(),
            'accessCounts' => $this->controls->access(),
            'auditing' => $this->controls->auditing(),
            'brand' => app(Branding::class),
            'generatedAt' => now(),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{from: string|null, to: string|null, who: string, action: string}
     */
    private function filters(array $input): array
    {
        return [
            'from' => isset($input['from']) ? (string) $input['from'] : null,
            'to' => isset($input['to']) ? (string) $input['to'] : null,
            'who' => trim((string) ($input['who'] ?? '')),
            'action' => trim((string) ($input['action'] ?? '')),
        ];
    }

    private function authorizeGroup(Request $request): void
    {
        abort_unless($this->access->managesGroup($request->user()), 403);
    }
}
