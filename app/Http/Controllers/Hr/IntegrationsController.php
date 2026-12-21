<?php

namespace App\Http\Controllers\Hr;

use App\Auth\MachineTokens;
use App\Hr\HrAccess;
use App\Hr\Integrations\ApiClients;
use App\Hr\Integrations\WebhookEndpoints;
use App\Hr\Integrations\WebhookEvents;
use App\Hr\Integrations\WebhookSigner;
use App\Http\Controllers\Controller;
use App\Models\HrAccessGrant;
use App\Models\HrApiClient;
use App\Models\HrCompany;
use App\Models\HrWebhookDelivery;
use App\Models\HrWebhookEndpoint;
use App\Models\MachineApiToken;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * The Integrations page of the People area, for HR for the whole group and administrators only: API
 * clients (ApiClients), webhook endpoints with their delivery log (WebhookEndpoints), the door scanner's upload token
 * (an attendance_import machine token, MachineTokens), and the API reference. A token or secret is shown once, in the
 * answer to the form that made it, and never kept in the session or a log.
 */
class IntegrationsController extends Controller
{
    public function __construct(
        private readonly HrAccess $access,
        private readonly ApiClients $clients,
        private readonly WebhookEndpoints $endpoints,
        private readonly WebhookEvents $events,
        private readonly MachineTokens $machineTokens,
    ) {}

    public function index(Request $request): View
    {
        $this->authorizeGroup($request);

        return $this->page();
    }

    public function reference(Request $request): View
    {
        $this->authorizeGroup($request);

        return view('hr.integrations.reference', [
            'scopes' => ApiClients::SCOPES,
            'events' => WebhookEvents::EVENTS,
            'base' => url('/api/hr/v1'),
        ]);
    }

    public function storeClient(Request $request): Response|RedirectResponse
    {
        $actor = $this->authorizeGroup($request);
        $input = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'scopes' => ['required', 'array', 'min:1'],
            'scopes.*' => ['required', 'string', Rule::in(array_keys(ApiClients::SCOPES))],
            'days' => ['nullable', 'integer', 'min:1', 'max:'.ApiClients::MAX_DAYS],
        ] + self::limitRules());

        $issued = $this->attempt(fn (): array => $this->clients->create($input['name'], $input['scopes'], self::limit($input), isset($input['days']) ? (int) $input['days'] : null, $actor));

        return $this->reveal('The token of '.$issued['client']->name, $issued['plain'], 'Copy it now: it is shown only this once. Send it as "Authorization: Bearer <token>".');
    }

    public function rotateClient(Request $request, HrApiClient $client): Response|RedirectResponse
    {
        $actor = $this->authorizeGroup($request);
        $plain = $this->attempt(fn (): string => $this->clients->rotate($client, $actor));

        return $this->reveal('The new token of '.$client->name, $plain, 'The old token stopped working. Copy this one now: it is shown only this once.');
    }

    public function revokeClient(Request $request, HrApiClient $client): RedirectResponse
    {
        $this->clients->revoke($client, $this->authorizeGroup($request));

        return redirect()->route('hr.integrations.index')->with('hr_status', $client->name.' was revoked. Its token no longer works.');
    }

    public function storeEndpoint(Request $request): Response|RedirectResponse
    {
        $actor = $this->authorizeGroup($request);
        $input = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'url' => ['required', 'string', 'max:500'],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => ['required', 'string', Rule::in(array_keys(WebhookEvents::EVENTS))],
        ] + self::limitRules());

        $registered = $this->attempt(fn (): array => $this->endpoints->register($input['name'], $input['url'], $input['events'], self::limit($input), $actor), 'url');

        return $this->reveal('The signing secret of '.$registered['endpoint']->name, $registered['secret'], 'Copy it now: it is shown only this once. Use it to check the '.WebhookSigner::HEADER.' header of every delivery.');
    }

    public function rotateEndpoint(Request $request, HrWebhookEndpoint $endpoint): Response
    {
        $secret = $this->endpoints->rotateSecret($endpoint, $this->authorizeGroup($request));

        return $this->reveal('The new signing secret of '.$endpoint->name, $secret, 'Deliveries from now on are signed with it. Copy it now: it is shown only this once.');
    }

    public function toggleEndpoint(Request $request, HrWebhookEndpoint $endpoint): RedirectResponse
    {
        $actor = $this->authorizeGroup($request);
        $input = $request->validate(['active' => ['required', 'boolean']]);
        $this->endpoints->setActive($endpoint, (bool) $input['active'], $actor);

        return redirect()->route('hr.integrations.index')->with('hr_status', $endpoint->name.((bool) $input['active'] ? ' is switched on.' : ' is switched off. Nothing is sent to it.'));
    }

    public function testEndpoint(Request $request, HrWebhookEndpoint $endpoint): RedirectResponse
    {
        $this->authorizeGroup($request);
        $delivery = $this->events->sendTest($endpoint);

        return redirect()->route('hr.integrations.index')->with('hr_status', $delivery === null
            ? 'Nothing is sent from the demo.'
            : 'A test event is on its way to '.$endpoint->name.'. Its result shows in the delivery log below.');
    }

    public function destroyEndpoint(Request $request, HrWebhookEndpoint $endpoint): RedirectResponse
    {
        $this->endpoints->remove($endpoint, $this->authorizeGroup($request));

        return redirect()->route('hr.integrations.index')->with('hr_status', $endpoint->name.' was removed.');
    }

    public function storeScannerToken(Request $request): Response|RedirectResponse
    {
        $actor = $this->authorizeGroup($request);
        $input = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'days' => ['required', 'integer', 'min:1', 'max:'.MachineTokens::MAX_DAYS],
        ]);

        $issued = $this->attempt(fn (): array => $this->machineTokens->issue($input['name'], (int) $input['days'], [MachineTokens::ABILITY_ATTENDANCE_IMPORT], $actor));

        return $this->reveal('The door scanner token '.$issued['token']->name, $issued['plain'], 'It only posts the scanner\'s Daily report to '.route('api.hr.attendance-imports.store').'. Copy it now: it is shown only this once.');
    }

    public function revokeScannerToken(Request $request, MachineApiToken $token): RedirectResponse
    {
        $actor = $this->authorizeGroup($request);
        abort_unless(self::isScannerToken($token), 404);
        $this->machineTokens->revoke($token, $actor);

        return redirect()->route('hr.integrations.index')->with('hr_status', $token->name.' was revoked.');
    }

    /** Only a token that does nothing but post attendance files is managed here; any other answers as missing. */
    public static function isScannerToken(MachineApiToken $token): bool
    {
        return array_values($token->abilities ?? []) === [MachineTokens::ABILITY_ATTENDANCE_IMPORT];
    }

    /**
     * @param  array{label: string, value: string, hint: string}|null  $revealed
     */
    private function page(?array $revealed = null): View
    {
        $companies = HrCompany::query()->orderBy('name')->get(['id', 'name', 'kind', 'country']);

        return view('hr.integrations.index', [
            'revealed' => $revealed,
            'clients' => HrApiClient::query()->with(['dataCompany:id,name', 'creator:id,name'])->latest('id')->limit(100)->get(),
            'endpoints' => HrWebhookEndpoint::query()->with('dataCompany:id,name')->latest('id')->limit(50)->get(),
            'deliveries' => HrWebhookDelivery::query()->with('endpoint:id,name')->latest('id')->limit(50)->get(),
            'scannerTokens' => $this->machineTokens->serviceTokens()->filter(fn (MachineApiToken $token): bool => self::isScannerToken($token))->values(),
            'scopes' => ApiClients::SCOPES,
            'events' => WebhookEvents::EVENTS,
            'levels' => HrAccessGrant::LEVELS,
            'companies' => $companies,
            'countries' => $companies->pluck('country')->unique()->sort()->values(),
            'maxDays' => ApiClients::MAX_DAYS,
            'scannerMaxDays' => MachineTokens::MAX_DAYS,
        ]);
    }

    /** Shows the page with a token or secret once, kept out of every cache. */
    private function reveal(string $label, string $value, string $hint): Response
    {
        return response($this->page(['label' => $label, 'value' => $value, 'hint' => $hint]))
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * Runs a change, turning a refusal into a form error on the given field.
     *
     * @template TResult
     *
     * @param  callable(): TResult  $change
     * @return TResult
     */
    private function attempt(callable $change, string $field = 'name'): mixed
    {
        try {
            return $change();
        } catch (InvalidArgumentException $refused) {
            throw ValidationException::withMessages([$field => $refused->getMessage()]);
        }
    }

    private function authorizeGroup(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $this->access->managesGroup($user), 403, 'Integrations are for HR for the whole group and administrators.');

        return $user;
    }

    /** @return array<string, list<mixed>> */
    private static function limitRules(): array
    {
        return [
            'data_level' => ['required', Rule::in(array_keys(HrAccessGrant::LEVELS))],
            'data_country' => ['nullable', 'required_if:data_level,'.HrAccessGrant::COUNTRY, 'string', 'size:2', 'alpha'],
            'data_company_id' => ['nullable', 'required_if:data_level,'.HrAccessGrant::COMPANY, 'integer', 'exists:hr_companies,id'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{level: string, country: string|null, company_id: int|null}
     */
    private static function limit(array $input): array
    {
        return [
            'level' => (string) $input['data_level'],
            'country' => isset($input['data_country']) ? (string) $input['data_country'] : null,
            'company_id' => isset($input['data_company_id']) ? (int) $input['data_company_id'] : null,
        ];
    }
}
