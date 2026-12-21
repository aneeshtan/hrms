<?php

namespace App\Http\Controllers\Hr;

use App\Hr\LeaveDenied;
use App\Hr\Links\LinkIdentity;
use App\Hr\Links\LinkPayloads;
use App\Hr\Links\Links;
use App\Http\Controllers\Controller;
use App\Jobs\Hr\SyncLinkedInstall;
use App\Models\HrLink;
use App\Models\HrLinkOutbox;
use App\Models\HrLinkSyncLog;
use App\Models\HrLinkTransfer;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * The Linked installs page, under Administration: HR for the whole group and administrators only.
 * A head office makes invitations (each shown once); a subsidiary pastes one to connect. Each link shows its state,
 * when the other install was last heard from, what is shared (chosen by the subsidiary, read-only at the head office),
 * pay (two people), the sync log and the actions on it. No secret is ever shown.
 */
class LinkedInstallsController extends Controller
{
    public function __construct(
        private readonly Links $links,
        private readonly LinkIdentity $identity,
    ) {}

    public function index(Request $request): View
    {
        $this->authorizeGroup($request);

        return $this->page();
    }

    public function rename(Request $request): RedirectResponse
    {
        $actor = $this->authorizeGroup($request);
        $input = $request->validate(['name' => ['required', 'string', 'max:'.LinkIdentity::MAX_NAME]]);
        $this->identity->rename($input['name'], $actor);

        return redirect()->route('hr.links.index')->with('hr_status', 'Other installs will know this install as '.trim($input['name']).'.');
    }

    public function invite(Request $request): Response
    {
        $actor = $this->authorizeGroup($request);
        $code = $this->attempt(fn (): string => $this->links->invite($actor), 'invitation');

        return response($this->page($code))->header('Cache-Control', 'no-store, private');
    }

    public function connect(Request $request): RedirectResponse
    {
        $actor = $this->authorizeGroup($request);
        $input = $request->validate(['invitation' => ['required', 'string', 'max:2000']]);
        $link = $this->attempt(fn (): HrLink => $this->links->connect($input['invitation'], $actor), 'invitation');

        return redirect()->route('hr.links.show', $link)->with('hr_status', 'Connected to '.$link->remote_name.'. Choose below what this install shares with it; nothing is shared until you do.');
    }

    public function show(Request $request, HrLink $link): View
    {
        $actor = $this->authorizeGroup($request);

        return view('hr.links.show', [
            'link' => $link,
            'explained' => LinkPayloads::EXPLAINED,
            'switches' => HrLink::SWITCHES,
            'logs' => HrLinkSyncLog::query()->where('link_id', $link->id)->latest('id')->limit(50)->get(),
            'outbox' => HrLinkOutbox::query()->where('link_id', $link->id)->where('status', '!=', HrLinkOutbox::DELIVERED)->latest('id')->limit(20)->get(['id', 'kind', 'status', 'attempts', 'last_error', 'next_attempt_at', 'created_at']),
            'payColumn' => Links::payColumn($link),
            'seesAllPay' => $this->links->seesAllPay($actor),
            'payRequester' => $link->pay_requested_by === null ? null : User::query()->find($link->pay_requested_by, ['id', 'name']),
            'actor' => $actor,
        ]);
    }

    public function sharing(Request $request, HrLink $link): RedirectResponse
    {
        $actor = $this->authorizeGroup($request);
        $input = $request->validate([
            'share_org' => ['sometimes', 'boolean'],
            'share_directory' => ['sometimes', 'boolean'],
            'share_leave' => ['sometimes', 'boolean'],
        ]);
        $this->attempt(fn () => $this->links->setSharing($link, [
            'share_org' => $request->boolean('share_org'),
            'share_directory' => $request->boolean('share_directory'),
            'share_leave' => $request->boolean('share_leave'),
        ] + $input, $actor), 'sharing');

        return redirect()->route('hr.links.show', $link)->with('hr_status', 'Sharing saved. The head office gets the change with the next sync, which has been started.');
    }

    public function requestPay(Request $request, HrLink $link): RedirectResponse
    {
        $actor = $this->authorizeGroup($request);
        $this->attempt(fn () => $this->links->requestPay($link, $actor), 'pay');

        return redirect()->route('hr.links.show', $link)->with('hr_status', 'Asked. A second person who sees pay for everyone approves it before pay is switched on.');
    }

    public function approvePay(Request $request, HrLink $link): RedirectResponse
    {
        $actor = $this->authorizeGroup($request);
        $this->attempt(fn () => $this->links->approvePay($link, $actor), 'pay');

        return redirect()->route('hr.links.show', $link)->with('hr_status', $link->isSubsidiary()
            ? 'Pay is switched on here. It is sent only while the head office also accepts it.'
            : 'This head office now accepts pay from '.$link->remote_name.', if it shares it.');
    }

    public function payOff(Request $request, HrLink $link): RedirectResponse
    {
        $actor = $this->authorizeGroup($request);
        $this->attempt(fn () => $this->links->payOff($link, $actor), 'pay');

        return redirect()->route('hr.links.show', $link)->with('hr_status', 'Pay is off for this link.'.($link->isHeadOffice() ? ' Pay received from it was erased.' : ''));
    }

    public function syncNow(Request $request, HrLink $link): RedirectResponse
    {
        $this->authorizeGroup($request);

        if (! $link->isSubsidiary() || ! $link->isConnected()) {
            throw ValidationException::withMessages(['sync' => 'Only a connected subsidiary sends its data; the head office waits for it.']);
        }

        SyncLinkedInstall::dispatch($link->id, true);

        return redirect()->route('hr.links.show', $link)->with('hr_status', 'A full sync has started in the background. The log below shows how it went.');
    }

    public function pause(Request $request, HrLink $link): RedirectResponse
    {
        $actor = $this->authorizeGroup($request);
        $this->attempt(fn () => $this->links->pause($link, $actor), 'link');

        return redirect()->route('hr.links.show', $link)->with('hr_status', 'Paused. Nothing is sent or taken on this link until it is resumed here.');
    }

    public function resume(Request $request, HrLink $link): RedirectResponse
    {
        $actor = $this->authorizeGroup($request);
        $this->attempt(fn () => $this->links->resume($link, $actor), 'link');

        return redirect()->route('hr.links.show', $link)->with('hr_status', 'Resumed.');
    }

    public function rotate(Request $request, HrLink $link): RedirectResponse
    {
        $actor = $this->authorizeGroup($request);
        $this->attempt(fn () => $this->links->rotate($link, $actor), 'link');

        return redirect()->route('hr.links.show', $link)->with('hr_status', 'The link has a new secret. The old one is still accepted for an hour.');
    }

    public function end(Request $request, HrLink $link): RedirectResponse
    {
        $actor = $this->authorizeGroup($request);
        $input = $request->validate(['keep' => [$link->isHeadOffice() ? 'required' : 'nullable', 'in:keep,erase']]);
        $erase = ($input['keep'] ?? 'keep') === 'erase';
        $this->attempt(fn () => $this->links->end($link, $erase, $actor), 'link');

        return redirect()->route('hr.links.show', $link)->with('hr_status', 'The link has ended. Nothing more is sent or taken.'.($link->isHeadOffice() ? ($erase ? ' Everything received from it was erased.' : ' What was received is kept, marked as no longer linked.') : ''));
    }

    public function erase(Request $request, HrLink $link): RedirectResponse
    {
        $actor = $this->authorizeGroup($request);
        $this->attempt(fn () => $this->links->erase($link, $actor), 'link');

        return redirect()->route('hr.links.show', $link)->with('hr_status', 'Everything received from '.$link->remote_name.' was erased.');
    }

    public function askToErase(Request $request, HrLink $link): RedirectResponse
    {
        $actor = $this->authorizeGroup($request);
        $this->attempt(fn () => $this->links->askToErase($link, $actor), 'link');

        return redirect()->route('hr.links.show', $link)->with('hr_status', 'The head office has been asked to erase everything this install sent. It does so as soon as the message reaches it.');
    }

    private function page(?string $invitation = null): View
    {
        $links = HrLink::query()->orderByRaw("case status when 'connected' then 0 when 'paused' then 1 else 2 end")->orderBy('remote_name')->get();

        return view('hr.links.index', [
            'invitation' => $invitation,
            'links' => $links,
            'installName' => $this->identity->name(),
            'isSubsidiary' => $links->contains(fn (HrLink $link): bool => $link->isSubsidiary() && ! $link->isEnded()),
            'waitingTransfers' => HrLinkTransfer::query()->where('direction', HrLinkTransfer::INCOMING)->where('status', HrLinkTransfer::WAITING)->count(),
            'invitationHours' => Links::INVITATION_HOURS,
        ]);
    }

    /**
     * @template TResult
     *
     * @param  callable(): TResult  $change
     * @return TResult
     */
    private function attempt(callable $change, string $field): mixed
    {
        try {
            return $change();
        } catch (InvalidArgumentException|LeaveDenied $refused) {
            throw ValidationException::withMessages([$field => $refused->getMessage()]);
        }
    }

    private function authorizeGroup(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $this->links->mayManage($user), 403, 'Linked installs are for HR for the whole group and administrators.');

        return $user;
    }
}
