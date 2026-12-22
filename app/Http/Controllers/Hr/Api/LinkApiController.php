<?php

namespace App\Http\Controllers\Hr\Api;

use App\Audit\AuditLogger;
use App\Demo\HrmsDemo;
use App\Hr\Integrations\ApiErrors;
use App\Hr\LeaveDenied;
use App\Hr\Links\LinkIdentity;
use App\Hr\Links\LinkReceiver;
use App\Hr\Links\Links;
use App\Hr\Links\LinkTransfers;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateHrLink;
use App\Models\HrLink;
use App\Models\HrLinkOutbox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use JsonException;

/**
 * The calls one linked install makes to another (App\Hr\Links), under /api/hr/link/v1: pairing with an invitation,
 * a subsidiary's sync to its head office, notices (pause, resume, end, erase, a new secret) and transfer messages.
 * Everything but pairing is signed (AuthenticateHrLink). The body must be one JSON object of limited depth; what is in
 * it is checked field by field. Answers and errors have the HR API's shape and never carry a secret.
 */
class LinkApiController extends Controller
{
    public function __construct(
        private readonly Links $links,
        private readonly LinkReceiver $receiver,
        private readonly LinkTransfers $transfers,
        private readonly LinkIdentity $identity,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Pairing, the one call without a signature. The invitation token is checked before anything else: until it is
     * known to be open, every failure (too large, not JSON, no token, a wrong or used one) gets the same 403, and
     * nothing is looked up. The throttle on the route counts every call, these included.
     */
    public function pair(Request $request): JsonResponse
    {
        if (HrmsDemo::active()) {
            return ApiErrors::response(404);
        }

        $body = strlen($request->getContent()) > 4096 ? null : json_decode($request->getContent(), true, 16);
        $token = is_array($body) && is_string($body['token'] ?? null) ? $body['token'] : '';

        if (! $this->links->invitationIsOpen($token)) {
            return ApiErrors::response(403, Links::INVITATION_REFUSED);
        }

        $offer = Validator::make((array) $body, [
            'token' => ['required', 'string', 'regex:/^[A-Za-z0-9]{48}$/'],
            'install_id' => ['required', 'string', 'regex:/^[a-z0-9]{32}$/'],
            'name' => ['required', 'string', 'max:120'],
            'url' => ['required', 'string', 'max:500'],
            'half' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
        ])->validate();

        try {
            return response()->json($this->links->acceptPairing($offer));
        } catch (InvalidArgumentException $refused) {
            return ApiErrors::response(403, $refused->getMessage());
        }
    }

    public function sync(Request $request): JsonResponse
    {
        $link = $this->link($request);

        if (! $link->isHeadOffice()) {
            return ApiErrors::response(403, 'Only a subsidiary sends its data to its head office.');
        }

        if (! $link->isConnected()) {
            return ApiErrors::response(409, $link->isEnded() ? 'This link has ended.' : 'This link is paused.');
        }

        $this->receiver->receive($link, $this->body($request));

        return response()->json([
            'accept_pay' => $link->accept_pay,
            'name' => $this->identity->name(),
            'siblings' => HrLink::query()->where('side', HrLink::HEAD_OFFICE)->where('status', HrLink::CONNECTED)->whereKeyNot($link->id)
                ->orderBy('remote_name')->limit(200)->get(['remote_install_id', 'remote_name'])
                ->map(fn (HrLink $sibling): array => ['install_id' => $sibling->remote_install_id, 'name' => $sibling->remote_name])->all(),
        ]);
    }

    public function notice(Request $request): JsonResponse
    {
        $link = $this->link($request);
        $current = $request->attributes->get(AuthenticateHrLink::CURRENT_SECRET) === true;
        $notice = Validator::make($this->body($request), [
            'event' => ['required', 'string', 'in:paused,resumed,ended,erase_request,rotate'],
            'half' => ['required_if:event,rotate', 'nullable', 'string', 'regex:/^[a-f0-9]{64}$/'],
        ])->validate();

        if ($link->isEnded() && $notice['event'] !== 'erase_request' && $notice['event'] !== 'ended') {
            return ApiErrors::response(409, 'This link has ended.');
        }

        match ($notice['event']) {
            'paused' => $link->status === HrLink::CONNECTED ? $link->forceFill(['status' => HrLink::PAUSED, 'paused_by' => HrLink::PAUSED_THERE])->save() : null,
            'resumed' => $link->status === HrLink::PAUSED && $link->paused_by === HrLink::PAUSED_THERE ? $link->forceFill(['status' => HrLink::CONNECTED, 'paused_by' => null])->save() : null,
            'ended' => $this->ended($link),
            'erase_request' => $this->eraseRequested($link),
            'rotate' => $this->rotate($link, (string) $notice['half'], $current),
        };

        return response()->json(['ok' => true]);
    }

    public function transfer(Request $request): JsonResponse
    {
        try {
            $this->transfers->receive($this->link($request), $this->body($request));
        } catch (LeaveDenied $refused) {
            return ApiErrors::response(422, $refused->getMessage());
        }

        return response()->json(['ok' => true]);
    }

    private function ended(HrLink $link): void
    {
        if (! $link->isEnded()) {
            $link->forceFill(['status' => HrLink::ENDED, 'paused_by' => null, 'ended_at' => now(), 'pay_requested_by' => null, 'pay_requested_at' => null])->save();
            HrLinkOutbox::query()->where('link_id', $link->id)->where('kind', '!=', 'notice')->where('status', HrLinkOutbox::PENDING)
                ->update(['status' => HrLinkOutbox::FAILED, 'last_error' => 'The link has ended.']);
            $this->audit->record('hr_link_ended_there', null, 'hr_link', $link->id, null, ['install' => $link->remote_name], withoutClient: true);
        }
    }

    private function eraseRequested(HrLink $link): void
    {
        if (! $link->isHeadOffice()) {
            abort(403, 'Only a head office keeps data from the other install.');
        }

        $this->receiver->eraseAll($link, null, 'Erased because '.$link->remote_name.' asked for what it sent to be erased.');
    }

    /** A new secret is taken only from the head office and only under the current secret, never the one kept after a rotation. */
    private function rotate(HrLink $link, string $half, bool $current): void
    {
        if (! $link->isSubsidiary()) {
            abort(403, 'Only a head office replaces the secret.');
        }

        if (! $current) {
            abort(403, 'A new secret is taken only in a call signed with the current one.');
        }

        $this->links->rotatedThere($link, $half);
    }

    private function link(Request $request): HrLink
    {
        $link = $request->attributes->get(AuthenticateHrLink::LINK);
        abort_unless($link instanceof HrLink, 401);

        return $link;
    }

    /** @return array<string, mixed> The body, which must be one JSON object. */
    private function body(Request $request): array
    {
        try {
            $body = json_decode($request->getContent(), true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            abort(400, 'The body is not valid JSON.');
        }

        if (! is_array($body) || (array_is_list($body) && $body !== [])) {
            abort(400, 'The body must be a JSON object.');
        }

        return $body;
    }
}
