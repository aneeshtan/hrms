<?php

namespace App\Hr\Links;

use App\Audit\AuditLogger;
use App\Hr\Access\HrScopes;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Jobs\Hr\SyncLinkedInstall;
use App\Models\HrLink;
use App\Models\HrLinkInvitation;
use App\Models\User;
use App\Notifications\HrNotice;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Pairing installs and looking after a link. A head office makes a one-time invitation, shown once, good for 72 hours
 * and one use, that carries its address and a token; a subsidiary's administrator pastes it, and the subsidiary calls
 * the head office over https. Each side adds a random half; both work out the same secret from the two halves and
 * keep it encrypted. The secret is never shown, logged or written to the audit log. An install is never linked to
 * itself, is the subsidiary of at most one head office, and may be the head office of many.
 *
 * Either side can pause or end the link; the head office can replace the secret. The sharing switches are the
 * subsidiary's, "accept pay" the head office's; switching pay on at either side takes someone who sees pay for the
 * whole install and a second such person to approve, never the same one. Every change is audited.
 */
class Links
{
    public const INVITATION_START = 'hrlink1.';

    public const INVITATION_HOURS = 72;

    /** How long the secret before a rotation is still accepted, in minutes. */
    public const PREVIOUS_SECRET_MINUTES = 60;

    /** The one answer to a pairing call whose invitation is not open, and to anything wrong before that is known. */
    public const INVITATION_REFUSED = 'The invitation is not valid: it was used already, has expired, or does not exist.';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly LinkIdentity $identity,
        private readonly LinkClient $client,
        private readonly LinkUrls $urls,
        private readonly LinkReceiver $receiver,
        private readonly LinkOutbox $outbox,
        private readonly HrAccess $access,
        private readonly HrScopes $scopes,
    ) {}

    /** Whether the person may open and change the Linked installs page: HR for the whole group and administrators. */
    public function mayManage(User $user): bool
    {
        return $this->access->managesGroup($user);
    }

    /** Whether the person sees pay for everyone at this install: the only people who may switch pay on. */
    public function seesAllPay(User $user): bool
    {
        return $this->access->managesGroup($user) && $this->scopes->pay($user)->isAll();
    }

    /** A new invitation, to be shown once. Only its hash is kept. */
    public function invite(User $actor): string
    {
        $this->assertNotSubsidiary('A subsidiary cannot invite other installs. Its head office does.');
        $token = Str::random(48);

        $invitation = HrLinkInvitation::query()->create([
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addHours(self::INVITATION_HOURS),
            'created_by' => $actor->id,
        ]);

        $this->audit->record('hr_link_invitation_created', $actor, 'hr_link_invitation', $invitation->id, null, ['expires_at' => $invitation->expires_at->toIso8601String()]);

        $code = json_encode(['u' => $this->identity->baseUrl(), 't' => $token, 'i' => $this->identity->id(), 'n' => $this->identity->name()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return self::INVITATION_START.rtrim(strtr(base64_encode((string) $code), '+/', '-_'), '=');
    }

    /**
     * A subsidiary connects to the head office that made the invitation.
     *
     * @throws InvalidArgumentException With the reason in plain words.
     */
    public function connect(string $invitation, User $actor): HrLink
    {
        $offer = self::readInvitation($invitation);

        if ($offer['install_id'] === $this->identity->id() || $offer['url'] === LinkUrls::normalise($this->identity->baseUrl())) {
            throw new InvalidArgumentException('This invitation was made by this install. An install cannot be linked to itself.');
        }

        $this->assertNotSubsidiary('This install already reports to a head office. End that link first.');

        if (HrLink::query()->where('remote_install_id', $offer['install_id'])->where('status', '!=', HrLink::ENDED)->exists()) {
            throw new InvalidArgumentException('This install is already linked to '.$offer['name'].'.');
        }

        $this->urls->check($offer['url']);
        $half = bin2hex(random_bytes(32));

        try {
            $answer = $this->client->pair($offer['url'], [
                'token' => $offer['token'],
                'install_id' => $this->identity->id(),
                'name' => $this->identity->name(),
                'url' => $this->identity->baseUrl(),
                'half' => $half,
            ]);
        } catch (LinkCallFailed $failed) {
            throw new InvalidArgumentException('The head office did not accept the invitation. '.$failed->getMessage());
        }

        if (! is_string($answer['link_key'] ?? null) || preg_match('/^[a-z0-9]{40}$/', $answer['link_key']) !== 1
            || ($answer['install_id'] ?? null) !== $offer['install_id']
            || ! is_string($answer['half'] ?? null) || preg_match('/^[a-f0-9]{64}$/', $answer['half']) !== 1
            || ! is_string($answer['name'] ?? null)) {
            throw new InvalidArgumentException('The head office\'s answer could not be read. Nothing was linked.');
        }

        $link = new HrLink([
            'link_key' => $answer['link_key'],
            'side' => HrLink::SUBSIDIARY,
            'remote_name' => LinkClient::clean($answer['name']) ?: $offer['name'],
            'remote_url' => $offer['url'],
            'remote_install_id' => $offer['install_id'],
            'created_by' => $actor->id,
        ]);
        $link->forceFill(['secret' => LinkSigner::secretFromHalves($half, $answer['half']), 'status' => HrLink::CONNECTED, 'last_contact_at' => now()])->save();

        $this->audit->record('hr_link_connected', $actor, 'hr_link', $link->id, null, ['side' => $link->side, 'install' => $link->remote_name, 'url' => $link->remote_url]);
        SyncLinkedInstall::dispatch($link->id, true)->afterCommit();

        return $link;
    }

    /**
     * Whether a pairing token belongs to an invitation that is unused and unexpired. It is looked up by its SHA-256
     * hash and compared again in constant time; nothing is claimed. Pairing checks this before anything else, so a
     * caller without a valid invitation learns nothing about this install and makes it look nothing up.
     */
    public function invitationIsOpen(string $token): bool
    {
        if (preg_match('/^[A-Za-z0-9]{48}$/', $token) !== 1) {
            return false;
        }

        $hash = hash('sha256', $token);
        $invitation = HrLinkInvitation::query()->where('token_hash', $hash)->whereNull('used_at')->where('expires_at', '>', now())->first();

        return $invitation instanceof HrLinkInvitation && hash_equals((string) $invitation->token_hash, $hash);
    }

    /**
     * The head office's side of pairing, answering the subsidiary's call. The invitation is checked first; only a
     * caller holding an open one reaches the other checks, the address check and its DNS lookup.
     *
     * @param  array{token: string, install_id: string, name: string, url: string, half: string}  $offer
     * @return array{link_key: string, install_id: string, name: string, half: string}
     *
     * @throws InvalidArgumentException
     */
    public function acceptPairing(array $offer): array
    {
        if (! $this->invitationIsOpen($offer['token'])) {
            throw new InvalidArgumentException(self::INVITATION_REFUSED);
        }

        $this->assertNotSubsidiary('This install is a subsidiary and cannot take subsidiaries of its own.');

        if ($offer['install_id'] === $this->identity->id()) {
            throw new InvalidArgumentException('An install cannot be linked to itself.');
        }

        $url = LinkUrls::normalise($offer['url']);
        $this->urls->check($url);

        if (HrLink::query()->where('remote_install_id', $offer['install_id'])->where('status', '!=', HrLink::ENDED)->exists()) {
            throw new InvalidArgumentException('That install is already linked to this one.');
        }

        $half = bin2hex(random_bytes(32));
        $key = Str::lower(Str::random(40));

        $link = DB::transaction(function () use ($offer, $url, $half, $key): HrLink {
            $invitation = HrLinkInvitation::query()->where('token_hash', hash('sha256', $offer['token']))->first();
            $claimed = $invitation === null ? 0 : HrLinkInvitation::query()->whereKey($invitation->id)
                ->whereNull('used_at')->where('expires_at', '>', now())->update(['used_at' => now()]);

            if ($claimed !== 1) {
                throw new InvalidArgumentException(self::INVITATION_REFUSED);
            }

            $link = new HrLink([
                'link_key' => $key,
                'side' => HrLink::HEAD_OFFICE,
                'remote_name' => LinkClient::clean($offer['name']) ?: 'Subsidiary',
                'remote_url' => $url,
                'remote_install_id' => $offer['install_id'],
                'created_by' => $invitation->created_by,
            ]);
            $link->forceFill(['secret' => LinkSigner::secretFromHalves($offer['half'], $half), 'status' => HrLink::CONNECTED, 'last_contact_at' => now()])->save();
            $invitation->forceFill(['link_id' => $link->id])->save();

            return $link;
        });

        $this->audit->record('hr_link_connected', null, 'hr_link', $link->id, null, ['side' => $link->side, 'install' => $link->remote_name, 'url' => $link->remote_url], withoutClient: true);

        return ['link_key' => $key, 'install_id' => $this->identity->id(), 'name' => $this->identity->name(), 'half' => $half];
    }

    /** Pauses sending and receiving on a link; the other install is told. */
    public function pause(HrLink $link, User $actor): void
    {
        if (! $link->isConnected()) {
            throw new LeaveDenied('Only a connected link can be paused.');
        }

        $link->forceFill(['status' => HrLink::PAUSED, 'paused_by' => HrLink::PAUSED_HERE])->save();
        $this->audit->record('hr_link_paused', $actor, 'hr_link', $link->id, null, ['install' => $link->remote_name]);
        $this->outbox->queue($link, 'notice', ['event' => 'paused']);
    }

    /** Resumes a link this install paused. */
    public function resume(HrLink $link, User $actor): void
    {
        if ($link->status !== HrLink::PAUSED || $link->paused_by !== HrLink::PAUSED_HERE) {
            throw new LeaveDenied($link->status === HrLink::PAUSED ? 'The other install paused this link; only it can resume.' : 'This link is not paused.');
        }

        $link->forceFill(['status' => HrLink::CONNECTED, 'paused_by' => null])->save();
        $this->audit->record('hr_link_resumed', $actor, 'hr_link', $link->id, null, ['install' => $link->remote_name]);
        $this->outbox->queue($link, 'notice', ['event' => 'resumed']);
    }

    /**
     * Ends a link at once: nothing more is sent or taken. A head office keeps what it received, marked as no longer
     * linked, or erases it.
     */
    public function end(HrLink $link, bool $erase, User $actor): void
    {
        if ($link->isEnded()) {
            throw new LeaveDenied('This link has already ended.');
        }

        $link->forceFill(['status' => HrLink::ENDED, 'paused_by' => null, 'ended_at' => now(), 'pay_requested_by' => null, 'pay_requested_at' => null])->save();
        $this->audit->record('hr_link_ended', $actor, 'hr_link', $link->id, null, ['install' => $link->remote_name, 'side' => $link->side, 'erase' => $erase && $link->isHeadOffice()]);
        $this->outbox->queue($link, 'notice', ['event' => 'ended']);

        if ($erase && $link->isHeadOffice()) {
            $this->receiver->eraseAll($link, $actor, 'Erased when the link was ended.');
        }
    }

    /** A head office erases what it kept from a link that has ended. */
    public function erase(HrLink $link, User $actor): int
    {
        if (! $link->isHeadOffice() || ! $link->isEnded()) {
            throw new LeaveDenied('Received data is erased here only after the link has ended. End the link and choose to erase.');
        }

        return $this->receiver->eraseAll($link, $actor, 'Erased by this head office after the link ended.');
    }

    /** A subsidiary asks its head office to erase everything it sent. */
    public function askToErase(HrLink $link, User $actor): void
    {
        if (! $link->isSubsidiary()) {
            throw new LeaveDenied('Only a subsidiary asks its head office to erase what it sent.');
        }

        $this->audit->record('hr_link_erase_requested', $actor, 'hr_link', $link->id, null, ['install' => $link->remote_name]);
        $this->outbox->queue($link, 'notice', ['event' => 'erase_request']);
    }

    /**
     * A head office replaces the link's secret. The new one is worked out on both sides from the old one and a random
     * half sent in a call signed with the old one; the old one is still accepted for an hour.
     */
    public function rotate(HrLink $link, User $actor): void
    {
        if (! $link->isHeadOffice() || ! $link->isConnected()) {
            throw new LeaveDenied('The head office replaces the secret of a connected link.');
        }

        $half = bin2hex(random_bytes(32));

        try {
            $this->client->call($link, 'notice', ['event' => 'rotate', 'half' => $half]);
        } catch (LinkCallFailed $failed) {
            throw new LeaveDenied('The subsidiary could not be reached, so the secret was not replaced. '.$failed->getMessage());
        }

        $this->switchSecret($link, $half);
        $this->audit->record('hr_link_secret_rotated', $actor, 'hr_link', $link->id, null, ['install' => $link->remote_name]);
    }

    /**
     * A subsidiary takes the new secret its head office sent in a rotate notice, signed with the current secret (the
     * caller refuses one signed with the secret kept after an earlier rotation). It takes effect at once: a pending
     * state would need both installs to agree on when to switch, which the protocol does not have. So that a rotation
     * nobody at the head office made cannot pass unseen, it is audited and every active member of group HR and every
     * administrator here is told. Someone holding a leaked secret can still send one; the way back is to end this link
     * (or have the head office end it) and pair again with a new invitation, which shares nothing with the old secret.
     */
    public function rotatedThere(HrLink $link, string $half): void
    {
        $this->switchSecret($link, $half);
        $this->audit->record('hr_link_secret_rotated_there', null, 'hr_link', $link->id, null, ['install' => $link->remote_name], withoutClient: true);

        foreach ($this->access->hrPeople(withAdministrators: true)->filter(fn (User $user): bool => $user->is_active && $this->mayManage($user)) as $member) {
            $member->notify(new HrNotice(
                HrNotice::LINK_SECRET_ROTATED,
                $link->remote_name.' replaced the secret of your link',
                'If nobody there did this on purpose, the secret may have leaked: end the link and pair again with a new invitation.',
                route('hr.links.show', $link),
            ));
        }
    }

    /** Moves a link to the next secret, keeping the old one for a short while. */
    public function switchSecret(HrLink $link, string $half): void
    {
        $link->forceFill([
            'previous_secret' => $link->secret,
            'previous_secret_until' => now()->addMinutes(self::PREVIOUS_SECRET_MINUTES),
            'secret' => LinkSigner::rotated($link->secret, $half),
        ])->save();
    }

    /**
     * A subsidiary turns sharing of organisation, directory or leave on or off. Pay has its own steps.
     *
     * @param  array<string, bool>  $switches  Any of share_org, share_directory, share_leave.
     */
    public function setSharing(HrLink $link, array $switches, User $actor): void
    {
        if (! $link->isSubsidiary()) {
            throw new LeaveDenied('What is shared is chosen by the subsidiary, which owns the data.');
        }

        foreach (['share_org', 'share_directory', 'share_leave'] as $switch) {
            if (array_key_exists($switch, $switches) && $link->{$switch} !== (bool) $switches[$switch]) {
                $link->forceFill([$switch => (bool) $switches[$switch]])->save();
                $this->audit->record('hr_link_sharing_changed', $actor, 'hr_link', $link->id, null, ['install' => $link->remote_name, 'switch' => $switch, 'on' => (bool) $switches[$switch]]);
            }
        }

        if ($link->isConnected()) {
            SyncLinkedInstall::dispatch($link->id, true)->afterCommit();
        }
    }

    /** The pay switch of this install on a link: "share pay" at a subsidiary, "accept pay" at a head office. */
    public static function payColumn(HrLink $link): string
    {
        return $link->isSubsidiary() ? 'share_pay' : 'accept_pay';
    }

    /** The first of two people asks for pay to be switched on; a second person with the same access approves. */
    public function requestPay(HrLink $link, User $actor): void
    {
        $this->assertPayPerson($actor);

        if ($link->{self::payColumn($link)} || $link->isEnded()) {
            throw new LeaveDenied('Pay is already switched on here, or the link has ended.');
        }

        $link->forceFill(['pay_requested_by' => $actor->id, 'pay_requested_at' => now()])->save();
        $this->audit->record('hr_link_pay_requested', $actor, 'hr_link', $link->id, null, ['install' => $link->remote_name, 'switch' => self::payColumn($link)]);

        foreach ($this->payPeople()->reject(fn (User $user): bool => $user->id === $actor->id) as $approver) {
            $approver->notify(new HrNotice(HrNotice::LINK_PAY_APPROVAL, 'Approve sharing pay with '.$link->remote_name, $actor->name.' asked to switch pay on for this link. Someone other than them approves it.', route('hr.links.show', $link)));
        }
    }

    public function approvePay(HrLink $link, User $actor): void
    {
        $this->assertPayPerson($actor);

        if ($link->pay_requested_by === null) {
            throw new LeaveDenied('Nobody has asked to switch pay on for this link.');
        }

        if ($link->pay_requested_by === $actor->id) {
            throw new LeaveDenied('You asked for this, so someone else who sees pay for everyone approves it.');
        }

        $requestedBy = $link->pay_requested_by;
        $link->forceFill([self::payColumn($link) => true, 'pay_requested_by' => null, 'pay_requested_at' => null])->save();
        $this->audit->record('hr_link_sharing_changed', $actor, 'hr_link', $link->id, null, ['install' => $link->remote_name, 'switch' => self::payColumn($link), 'on' => true, 'asked_by' => $requestedBy]);

        if ($link->isSubsidiary() && $link->isConnected()) {
            SyncLinkedInstall::dispatch($link->id, true)->afterCommit();
        }
    }

    /** Pay off, or a waiting request withdrawn: one person is enough to share less. */
    public function payOff(HrLink $link, User $actor): void
    {
        if (! $this->mayManage($actor)) {
            throw new LeaveDenied('Only HR for the whole group changes what is shared.');
        }

        $was = (bool) $link->{self::payColumn($link)};
        $link->forceFill([self::payColumn($link) => false, 'pay_requested_by' => null, 'pay_requested_at' => null])->save();
        $this->audit->record('hr_link_sharing_changed', $actor, 'hr_link', $link->id, null, ['install' => $link->remote_name, 'switch' => self::payColumn($link), 'on' => false, 'was_on' => $was]);

        if ($link->isHeadOffice()) {
            $this->receiver->forgetDataset($link, 'pay_components');
            $this->receiver->forgetDataset($link, 'pay_runs');
        }
    }

    /**
     * The parts of an invitation, checked.
     *
     * @return array{url: string, token: string, install_id: string, name: string}
     *
     * @throws InvalidArgumentException
     */
    public static function readInvitation(string $invitation): array
    {
        $invitation = trim($invitation);
        $refused = new InvalidArgumentException('That is not an invitation from another install. Paste the whole invitation, as it was given.');

        if (! str_starts_with($invitation, self::INVITATION_START) || strlen($invitation) > 2000) {
            throw $refused;
        }

        $json = base64_decode(strtr(substr($invitation, strlen(self::INVITATION_START)), '-_', '+/'), true);
        $parts = is_string($json) ? json_decode($json, true, 4) : null;

        if (! is_array($parts) || ! is_string($parts['u'] ?? null) || ! is_string($parts['t'] ?? null) || ! is_string($parts['i'] ?? null) || ! is_string($parts['n'] ?? null)
            || preg_match('/^[A-Za-z0-9]{48}$/', $parts['t']) !== 1 || preg_match('/^[a-z0-9]{32}$/', $parts['i']) !== 1) {
            throw $refused;
        }

        return ['url' => LinkUrls::normalise($parts['u']), 'token' => $parts['t'], 'install_id' => $parts['i'], 'name' => LinkClient::clean($parts['n']) ?: 'Head office'];
    }

    /** @return Collection<int, User> */
    private function payPeople(): Collection
    {
        return $this->access->hrPeople(withAdministrators: true)->filter(fn (User $user): bool => $user->is_active && $this->seesAllPay($user))->values();
    }

    private function assertPayPerson(User $actor): void
    {
        if (! $this->seesAllPay($actor)) {
            throw new LeaveDenied('Only someone who sees pay for everyone at this install switches pay sharing on.');
        }
    }

    private function assertNotSubsidiary(string $message): void
    {
        if (HrLink::query()->where('side', HrLink::SUBSIDIARY)->where('status', '!=', HrLink::ENDED)->exists()) {
            throw new InvalidArgumentException($message);
        }
    }
}
