<?php

namespace App\Hr\Links;

use App\Audit\AuditLogger;
use App\Auth\Role;
use App\Auth\SetupLinks;
use App\Hr\Exits\Separations;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\LeaveType;
use App\Models\Department;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrCompany;
use App\Models\HrLeaveType;
use App\Models\HrLink;
use App\Models\HrLinkTransfer;
use App\Models\LeaveAdjustment;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Moving a person from one linked install to another: from a subsidiary to its head office, from a head office to a
 * subsidiary, or between two subsidiaries through their head office, which passes it on only when both links are
 * connected.
 *
 * HR who looks after the person starts it with an effective date and a destination; a second person in HR who also
 * looks after them approves it, and only then does anything leave. The receiving install shows it to HR for the whole
 * group, who accept it (choosing company, department and manager) or decline it with a reason. Accepting creates the
 * account with no password, waiting for the one-time setup link shown once to whoever accepted, and the employee file
 * from what was sent; leave balances become opening balances and pay comes only where pay crosses the link. The answer
 * goes back in the same transaction, so an account is never made without the sender being told. The sender then records
 * the person as leaving on the effective date through the exit records (Separations), with the reason "Transferred to
 * <install>". Accepting twice never makes two accounts, and an email that already has an account here is refused,
 * never merged. Both sides audit every step.
 */
class LinkTransfers
{
    /** The statuses in which a transfer of the person is still in progress at the sender. */
    public const OPEN = [HrLinkTransfer::PREPARING, HrLinkTransfer::SENT, HrLinkTransfer::ACCEPTED];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly HrAccess $access,
        private readonly LinkIdentity $identity,
        private readonly LinkOutbox $outbox,
        private readonly LinkPayloads $payloads,
        private readonly SetupLinks $setupLinks,
        private readonly Separations $separations,
    ) {}

    /**
     * The places a person can be transferred to from here: each connected link, and for a subsidiary each other
     * subsidiary of its head office.
     *
     * @return list<array{value: string, label: string, link: HrLink, to: string}>
     */
    public function destinations(): array
    {
        $choices = [];

        foreach (HrLink::query()->where('status', HrLink::CONNECTED)->orderBy('remote_name')->get() as $link) {
            $choices[] = ['value' => (string) $link->id, 'label' => $link->remote_name.' ('.strtolower($link->remoteRole()).')', 'link' => $link, 'to' => $link->remote_install_id];

            if ($link->isSubsidiary()) {
                foreach ((array) $link->siblings as $sibling) {
                    $choices[] = ['value' => $link->id.':'.$sibling['install_id'], 'label' => $sibling['name'].' (through '.$link->remote_name.')', 'link' => $link, 'to' => $sibling['install_id']];
                }
            }
        }

        return $choices;
    }

    /** HR who looks after the person starts a transfer. Nothing is sent until a second person approves it. */
    public function start(User $person, string $destination, string $effectiveOn, User $actor): HrLinkTransfer
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);
        $this->access->authorizePerson($actor, $person);

        if ($person->id === $actor->id) {
            throw new LeaveDenied('Someone else in HR starts your own transfer.');
        }

        if (! $person->is_active || EmployeeProfile::query()->where('user_id', $person->id)->whereNotNull('left_on')->exists()) {
            throw new LeaveDenied($person->name.' has left, so they cannot be transferred.');
        }

        $choice = collect($this->destinations())->firstWhere('value', $destination);

        if ($choice === null) {
            throw new LeaveDenied('Choose one of the connected installs listed.');
        }

        $effective = CarbonImmutable::createFromFormat('!Y-m-d', $effectiveOn, 'UTC');

        if ($effective === false || $effective->lt(LeaveDesk::today())) {
            throw new LeaveDenied('Choose an effective date from today on.');
        }

        if (HrLinkTransfer::query()->where('user_id', $person->id)->where('direction', HrLinkTransfer::OUTGOING)->whereIn('status', self::OPEN)->exists()) {
            throw new LeaveDenied($person->name.' already has a transfer in progress.');
        }

        $transfer = HrLinkTransfer::query()->create([
            'transfer_id' => (string) Str::uuid(),
            'direction' => HrLinkTransfer::OUTGOING,
            'link_id' => $choice['link']->id,
            'to_install_id' => $choice['to'],
            'destination_name' => mb_substr(Str::before($choice['label'], ' ('), 0, 120),
            'origin_name' => mb_substr($this->identity->name(), 0, 120),
            'user_id' => $person->id,
            'person_name' => mb_substr($person->name, 0, 160),
            'effective_on' => $effective->toDateString(),
            'status' => HrLinkTransfer::PREPARING,
            'pay_included' => false,
            'created_by' => $actor->id,
        ]);

        $this->audit->record('hr_link_transfer_started', $actor, 'hr_link_transfer', $transfer->id, null, ['user_id' => $person->id, 'to' => $transfer->destination_name, 'effective_on' => $transfer->effective_on->toDateString()]);

        foreach ($this->approvers($transfer) as $approver) {
            $approver->notify(new HrNotice(HrNotice::LINK_TRANSFER_WAITING, 'A transfer is waiting for your approval', $actor->name.' started a transfer to '.$transfer->destination_name.'. Someone other than them approves it.', route('hr.links.transfers.index')));
        }

        return $transfer;
    }

    /** Whether the person may approve a transfer at the sender: HR who looks after the person, not who started it. */
    public function mayApprove(User $actor, HrLinkTransfer $transfer): bool
    {
        return $transfer->status === HrLinkTransfer::PREPARING
            && $transfer->person !== null
            && $this->access->managesPerson($actor, $transfer->person)
            && $actor->id !== $transfer->created_by
            && $actor->id !== $transfer->user_id;
    }

    /** The second person approves, and the transfer is sent. */
    public function approve(HrLinkTransfer $transfer, User $actor): void
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);

        if ($transfer->direction !== HrLinkTransfer::OUTGOING || $transfer->status !== HrLinkTransfer::PREPARING) {
            throw new LeaveDenied('This transfer is not waiting for approval.');
        }

        $person = $transfer->person()->firstOrFail();
        $this->access->authorizePerson($actor, $person);

        if ($actor->id === $transfer->created_by) {
            throw new LeaveDenied('You started this transfer, so someone else in HR approves it.');
        }

        if (! $this->mayApprove($actor, $transfer)) {
            throw new LeaveDenied('The person being transferred cannot approve it. Another person in HR does.');
        }

        $link = $transfer->link()->firstOrFail();

        if (! $link->isConnected()) {
            throw new LeaveDenied('The link to '.$link->remote_name.' is not connected, so nothing can be sent.');
        }

        $withPay = $link->payAgreed();
        $data = $this->payloads->transferPerson($person, $withPay, LeaveDesk::today());

        DB::transaction(function () use ($transfer, $actor, $link, $withPay, $data): void {
            $transfer->forceFill(['status' => HrLinkTransfer::SENT, 'approved_by' => $actor->id, 'approved_at' => now(), 'pay_included' => $withPay])->save();
            $this->outbox->queue($link, 'transfer', [
                'event' => 'offer',
                'transfer_id' => $transfer->transfer_id,
                'to_install_id' => $transfer->to_install_id,
                'origin_name' => $transfer->origin_name,
                'effective_on' => $transfer->effective_on->toDateString(),
            ] + $data);
        });

        $this->audit->record('hr_link_transfer_approved', $actor, 'hr_link_transfer', $transfer->id, null, ['user_id' => $transfer->user_id, 'started_by' => $transfer->created_by, 'to' => $transfer->destination_name, 'pay_included' => $withPay]);
    }

    /** A transfer still waiting for its second person is called off. */
    public function cancel(HrLinkTransfer $transfer, User $actor): void
    {
        Gate::forUser($actor)->authorize(HrAccess::PERMISSION);

        if ($transfer->direction !== HrLinkTransfer::OUTGOING || $transfer->status !== HrLinkTransfer::PREPARING) {
            throw new LeaveDenied('Only a transfer that has not been sent can be cancelled.');
        }

        $this->access->authorizePerson($actor, $transfer->person()->firstOrFail());
        $transfer->forceFill(['status' => HrLinkTransfer::CANCELLED])->save();
        $this->audit->record('hr_link_transfer_cancelled', $actor, 'hr_link_transfer', $transfer->id, null, ['user_id' => $transfer->user_id]);
    }

    /**
     * A transfer message from the other install of a link: an offer to take a person, or the answer to one sent.
     *
     * @param  array<string, mixed>  $message
     */
    public function receive(HrLink $link, array $message): void
    {
        if (! $link->isConnected()) {
            throw new LeaveDenied('This link is not connected.');
        }

        match ($message['event'] ?? null) {
            'offer' => $this->receiveOffer($link, $message),
            'answer' => $this->receiveAnswer($link, $message),
            default => throw new LeaveDenied('Unknown transfer message.'),
        };
    }

    /**
     * HR for the whole group takes the person on. Creates the account (no password) and the file, and queues the
     * answer, all in one transaction. Returns the one-time setup link to hand to the person; on a repeated accept it
     * returns null and creates nothing.
     *
     * @param  array{company_id: int, department_id?: int|null, reports_to_id?: int|null}  $placement
     */
    public function accept(HrLinkTransfer $transfer, array $placement, User $actor): ?string
    {
        $this->access->authorizeGroup($actor);

        $company = HrCompany::query()->find($placement['company_id'] ?? 0);

        if ($company === null) {
            throw new LeaveDenied('Choose the company the person joins.');
        }

        $department = isset($placement['department_id']) ? Department::query()->active()->find($placement['department_id']) : null;
        $manager = isset($placement['reports_to_id']) ? User::query()->where('is_active', true)->find($placement['reports_to_id']) : null;

        return DB::transaction(function () use ($transfer, $company, $department, $manager, $actor): ?string {
            $transfer = HrLinkTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();

            if ($transfer->direction !== HrLinkTransfer::INCOMING) {
                throw new LeaveDenied('This is not a transfer to this install.');
            }

            if ($transfer->status === HrLinkTransfer::ACCEPTED && $transfer->created_user_id !== null) {
                return null;
            }

            if ($transfer->status !== HrLinkTransfer::WAITING) {
                throw new LeaveDenied('This transfer has already been decided.');
            }

            $link = $transfer->link()->firstOrFail();

            if (! $link->isConnected()) {
                throw new LeaveDenied('The link to '.$link->remote_name.' is not connected, so the sender could not be told. Nothing was created.');
            }

            $data = (array) $transfer->payload;
            $person = (array) ($data['person'] ?? []);
            $email = mb_strtolower((string) ($person['work_email'] ?? ''));

            if ($email === '' || User::query()->whereRaw('lower(email) = ?', [$email])->exists()) {
                throw new LeaveDenied('Someone here already has an account with '.($email ?: 'that email').'. Nothing was created and nothing was merged: decline the transfer, or ask the sending install to correct the email and send it again.');
            }

            $user = User::query()->create([
                'name' => (string) $person['name'],
                'email' => $email,
                'role' => Role::Employee,
                'is_active' => true,
            ]);
            $user->forceFill(['department_id' => $department?->id, 'reports_to_id' => $manager?->id])->save();

            $profile = new EmployeeProfile(['user_id' => $user->id]);
            $profile->forceFill([
                'company_id' => $company->id,
                'designation' => $person['job_title'] ?? null,
                'employment_type' => array_key_exists((string) ($person['employment_type'] ?? ''), EmployeeProfile::EMPLOYMENT_TYPES) ? $person['employment_type'] : 'employee',
                'joined_on' => $person['joined_group_on'] ?? $transfer->effective_on->toDateString(),
                'previous_employee_no' => $person['employee_no'] ?? null,
                'work_email' => $email,
                'date_of_birth' => $person['date_of_birth'] ?? null,
                'nationality' => $person['nationality'] ?? null,
                'gender' => $person['gender'] ?? null,
                'personal_phone' => $person['personal_phone'] ?? null,
                'emergency_contact' => $person['emergency_contact'] ?? null,
            ])->save();

            $carried = $this->openingBalances($user, $data['balances'] ?? [], $transfer, $actor);

            if ($transfer->pay_included && $link->payAgreed() && is_array($data['pay'] ?? null)) {
                $pay = new EmployeePay(['user_id' => $user->id, 'effective_on' => $transfer->effective_on->toDateString(), 'currency' => (string) $data['pay']['currency'], 'reason' => 'Transferred from '.$transfer->origin_name, 'created_by' => $actor->id]);

                foreach (array_keys(EmployeePay::PARTS) as $part) {
                    $pay->{$part} = number_format((float) ($data['pay'][$part] ?? 0), 2, '.', '');
                }

                $pay->save();
            }

            $transfer->forceFill([
                'status' => HrLinkTransfer::ACCEPTED,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'created_user_id' => $user->id,
                'payload' => ['documents' => $data['documents'] ?? [], 'history' => $data['history'] ?? [], 'balances_carried' => $carried],
            ])->save();

            $this->outbox->queue($link, 'transfer', ['event' => 'answer', 'transfer_id' => $transfer->transfer_id, 'accepted' => true, 'receiver_name' => $this->identity->name()]);
            $this->audit->record('hr_link_transfer_accepted', $actor, 'hr_link_transfer', $transfer->id, null, ['transfer_id' => $transfer->transfer_id, 'user_id' => $user->id, 'from' => $transfer->origin_name, 'company_id' => $company->id, 'pay_included' => $transfer->pay_included]);

            return $this->setupLinks->issue($user, $actor);
        });
    }

    /** HR for the whole group declines a transfer, with the reason the sender sees. What was sent is discarded. */
    public function decline(HrLinkTransfer $transfer, string $reason, User $actor): void
    {
        $this->access->authorizeGroup($actor);
        $reason = mb_substr(trim($reason), 0, 500);

        if ($reason === '') {
            throw new LeaveDenied('Give the reason the sender will see.');
        }

        DB::transaction(function () use ($transfer, $reason, $actor): void {
            $transfer = HrLinkTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();

            if ($transfer->direction !== HrLinkTransfer::INCOMING || $transfer->status !== HrLinkTransfer::WAITING) {
                throw new LeaveDenied('This transfer has already been decided.');
            }

            $transfer->forceFill(['status' => HrLinkTransfer::DECLINED, 'decline_reason' => $reason, 'decided_by' => $actor->id, 'decided_at' => now(), 'payload' => null])->save();
            $link = $transfer->link()->firstOrFail();

            if (! $link->isEnded()) {
                $this->outbox->queue($link, 'transfer', ['event' => 'answer', 'transfer_id' => $transfer->transfer_id, 'accepted' => false, 'reason' => $reason, 'receiver_name' => $this->identity->name()]);
            }

            $this->audit->record('hr_link_transfer_declined', $actor, 'hr_link_transfer', $transfer->id, null, ['transfer_id' => $transfer->transfer_id, 'from' => $transfer->origin_name]);
        });
    }

    /**
     * HR who may approve a transfer at the sender.
     *
     * @return Collection<int, User>
     */
    public function approvers(HrLinkTransfer $transfer): Collection
    {
        $person = $transfer->person;

        return $this->access->hrPeople(true, about: $person)->filter(fn (User $member): bool => $member->is_active && $this->mayApprove($member, $transfer))->values();
    }

    /** @param  array<string, mixed>  $message */
    private function receiveOffer(HrLink $link, array $message): void
    {
        $offer = Validator::make($message, [
            'event' => ['required', 'in:offer'],
            'transfer_id' => ['required', 'uuid'],
            'to_install_id' => ['required', 'string', 'regex:/^[a-z0-9]{32}$/'],
            'origin_name' => ['required', 'string', 'max:120'],
            'effective_on' => ['required', 'date_format:Y-m-d'],
            'person' => ['required', 'array:name,work_email,job_title,grade,employment_type,employee_no,joined_group_on,date_of_birth,nationality,gender,personal_phone,emergency_contact'],
            'person.name' => ['required', 'string', 'max:160'],
            'person.work_email' => ['required', 'string', 'email', 'max:191'],
            'person.job_title' => ['nullable', 'string', 'max:160'],
            'person.grade' => ['nullable', 'string', 'max:80'],
            'person.employment_type' => ['nullable', 'string', 'max:30'],
            'person.employee_no' => ['nullable', 'string', 'max:40'],
            'person.joined_group_on' => ['nullable', 'date_format:Y-m-d'],
            'person.date_of_birth' => ['nullable', 'date_format:Y-m-d'],
            'person.nationality' => ['nullable', 'string', 'max:60'],
            'person.gender' => ['nullable', 'string', 'max:20'],
            'person.personal_phone' => ['nullable', 'string', 'max:40'],
            'person.emergency_contact' => ['nullable', 'string', 'max:300'],
            'history' => ['present', 'array', 'list', 'max:20'],
            'history.*' => ['array:date,kind'],
            'history.*.date' => ['required', 'date_format:Y-m-d'],
            'history.*.kind' => ['required', 'string', 'max:40'],
            'balances' => ['present', 'array', 'list', 'max:30'],
            'balances.*' => ['array:key,label,left'],
            'balances.*.key' => ['required', 'string', 'max:60'],
            'balances.*.label' => ['required', 'string', 'max:80'],
            'balances.*.left' => ['required', 'numeric', 'min:-1000', 'max:1000'],
            'documents' => ['present', 'array', 'list', 'max:50'],
            'documents.*' => ['array:kind,expires_on'],
            'documents.*.kind' => ['required', 'string', 'max:60'],
            'documents.*.expires_on' => ['nullable', 'date_format:Y-m-d'],
            'pay' => ['nullable', 'array:currency,basic,housing,transport,other'],
            'pay.currency' => ['required_with:pay', 'string', 'regex:/^[A-Z]{3}$/'],
            'pay.basic' => ['required_with:pay', 'numeric', 'min:0', 'max:1000000000'],
            'pay.housing' => ['required_with:pay', 'numeric', 'min:0', 'max:1000000000'],
            'pay.transport' => ['required_with:pay', 'numeric', 'min:0', 'max:1000000000'],
            'pay.other' => ['required_with:pay', 'numeric', 'min:0', 'max:1000000000'],
        ])->validate();

        $origin = $link->remote_name;

        if ($offer['to_install_id'] !== $this->identity->id()) {
            $this->relayOffer($link, $offer);

            return;
        }

        if (HrLinkTransfer::query()->where('transfer_id', $offer['transfer_id'])->where('direction', HrLinkTransfer::INCOMING)->exists()) {
            return;
        }

        $withPay = $link->payAgreed() && isset($offer['pay']);
        $relayedFrom = $offer['origin_name'] !== $origin && $link->isSubsidiary() ? $offer['origin_name'].' (through '.$origin.')' : $origin;

        $transfer = HrLinkTransfer::query()->create([
            'transfer_id' => $offer['transfer_id'],
            'direction' => HrLinkTransfer::INCOMING,
            'link_id' => $link->id,
            'to_install_id' => $this->identity->id(),
            'destination_name' => mb_substr($this->identity->name(), 0, 120),
            'origin_name' => mb_substr($relayedFrom, 0, 120),
            'person_name' => $offer['person']['name'],
            'effective_on' => $offer['effective_on'],
            'status' => HrLinkTransfer::WAITING,
            'pay_included' => $withPay,
            'payload' => [
                'person' => $offer['person'],
                'history' => $offer['history'],
                'balances' => $offer['balances'],
                'documents' => $offer['documents'],
                'pay' => $withPay ? $offer['pay'] : null,
            ],
        ]);

        $this->audit->record('hr_link_transfer_received', null, 'hr_link_transfer', $transfer->id, null, ['transfer_id' => $transfer->transfer_id, 'from' => $transfer->origin_name, 'pay_included' => $withPay], withoutClient: true);

        foreach ($this->access->hrPeople(withAdministrators: true)->filter(fn (User $user): bool => $user->is_active && $this->access->managesGroup($user)) as $member) {
            $member->notify(new HrNotice(HrNotice::LINK_TRANSFER_WAITING, 'A person is being transferred to you from '.$transfer->origin_name, 'Accept or decline the transfer of '.$transfer->person_name.'.', route('hr.links.transfers.show', $transfer)));
        }
    }

    /**
     * A head office passes a transfer between two of its subsidiaries on, when both links are connected. Pay goes on
     * only when it crosses both links.
     *
     * @param  array<string, mixed>  $offer
     */
    private function relayOffer(HrLink $from, array $offer): void
    {
        if (! $from->isHeadOffice()) {
            throw new LeaveDenied('This transfer is for another install.');
        }

        $onward = HrLink::query()->where('side', HrLink::HEAD_OFFICE)->where('status', HrLink::CONNECTED)
            ->where('remote_install_id', $offer['to_install_id'])->whereKeyNot($from->id)->first();

        if ($onward === null) {
            throw new LeaveDenied('The install this transfer is for is not connected to this head office.');
        }

        if (HrLinkTransfer::query()->where('transfer_id', $offer['transfer_id'])->where('direction', HrLinkTransfer::RELAY)->exists()) {
            return;
        }

        $withPay = $from->payAgreed() && $onward->payAgreed() && isset($offer['pay']);

        DB::transaction(function () use ($from, $onward, $offer, $withPay): void {
            $relay = HrLinkTransfer::query()->create([
                'transfer_id' => $offer['transfer_id'],
                'direction' => HrLinkTransfer::RELAY,
                'link_id' => $from->id,
                'relay_link_id' => $onward->id,
                'to_install_id' => $offer['to_install_id'],
                'destination_name' => $onward->remote_name,
                'origin_name' => $from->remote_name,
                'person_name' => $offer['person']['name'],
                'effective_on' => $offer['effective_on'],
                'status' => HrLinkTransfer::SENT,
                'pay_included' => $withPay,
            ]);

            $this->outbox->queue($onward, 'transfer', ['origin_name' => $from->remote_name, 'pay' => $withPay ? $offer['pay'] : null] + $offer);
            $this->audit->record('hr_link_transfer_relayed', null, 'hr_link_transfer', $relay->id, null, ['transfer_id' => $relay->transfer_id, 'from' => $from->remote_name, 'to' => $onward->remote_name, 'pay_included' => $withPay], withoutClient: true);
        });
    }

    /** @param  array<string, mixed>  $message */
    private function receiveAnswer(HrLink $link, array $message): void
    {
        $answer = Validator::make($message, [
            'event' => ['required', 'in:answer'],
            'transfer_id' => ['required', 'uuid'],
            'accepted' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'max:500'],
            'receiver_name' => ['required', 'string', 'max:120'],
        ])->validate();

        $relay = HrLinkTransfer::query()->where('transfer_id', $answer['transfer_id'])->where('direction', HrLinkTransfer::RELAY)->where('relay_link_id', $link->id)->first();

        if ($relay !== null) {
            if ($relay->status === HrLinkTransfer::SENT) {
                DB::transaction(function () use ($relay, $answer): void {
                    $relay->forceFill(['status' => $answer['accepted'] ? HrLinkTransfer::ACCEPTED : HrLinkTransfer::DECLINED, 'decline_reason' => $answer['reason'] ?? null, 'decided_at' => now()])->save();
                    $this->outbox->queue($relay->link()->firstOrFail(), 'transfer', $answer);
                });
            }

            return;
        }

        $transfer = HrLinkTransfer::query()->where('transfer_id', $answer['transfer_id'])->where('direction', HrLinkTransfer::OUTGOING)->where('link_id', $link->id)->first();

        if ($transfer === null) {
            throw new LeaveDenied('No transfer with that id was sent on this link.');
        }

        if ($transfer->status !== HrLinkTransfer::SENT) {
            return;
        }

        if (! $answer['accepted']) {
            $transfer->forceFill(['status' => HrLinkTransfer::DECLINED, 'decline_reason' => $answer['reason'] ?? null, 'decided_at' => now()])->save();
            $this->audit->record('hr_link_transfer_declined_there', null, 'hr_link_transfer', $transfer->id, null, ['user_id' => $transfer->user_id, 'by' => $transfer->destination_name], withoutClient: true);
            $this->tellSender($transfer, 'The transfer of '.$transfer->person_name.' was declined', 'Reason given: '.($answer['reason'] ?? 'none').'.');

            return;
        }

        $transfer->forceFill(['status' => HrLinkTransfer::ACCEPTED, 'decided_at' => now()])->save();
        $this->audit->record('hr_link_transfer_accepted_there', null, 'hr_link_transfer', $transfer->id, null, ['user_id' => $transfer->user_id, 'by' => $transfer->destination_name], withoutClient: true);
        $this->recordLeaving($transfer);
    }

    /** The sender records the person as leaving on the effective date, through the exit records. */
    private function recordLeaving(HrLinkTransfer $transfer): void
    {
        $person = $transfer->person;
        $recorder = User::query()->find($transfer->approved_by) ?? User::query()->find($transfer->created_by);

        if ($person === null || $recorder === null) {
            $this->tellSender($transfer, 'The transfer of '.$transfer->person_name.' was accepted', 'Record their leaving yourself: the person or the HR who approved the transfer is no longer here.');

            return;
        }

        try {
            $this->separations->recordTransfer($person, $transfer->effective_on, 'Transferred to '.$transfer->destination_name, $transfer->created_by, $recorder);
        } catch (LeaveDenied $refused) {
            $this->tellSender($transfer, 'The transfer of '.$transfer->person_name.' was accepted', 'Their leaving could not be recorded: '.$refused->getMessage().' Record it yourself on Resignation & exit.');

            return;
        }

        $transfer->forceFill(['status' => HrLinkTransfer::COMPLETED])->save();
        $this->tellSender($transfer, 'The transfer of '.$transfer->person_name.' was accepted', $transfer->destination_name.' accepted it. Their last working day here is recorded as '.$transfer->effective_on->format('j M Y').'.');
    }

    private function tellSender(HrLinkTransfer $transfer, string $title, string $body): void
    {
        foreach (User::query()->whereIn('id', array_filter([$transfer->created_by, $transfer->approved_by]))->where('is_active', true)->get() as $member) {
            $member->notify(new HrNotice(HrNotice::LINK_TRANSFER_DECIDED, $title, $body, route('hr.links.transfers.index')));
        }
    }

    /**
     * Opening balances for the kinds of leave this install also has; the rest are listed on the transfer only.
     *
     * @param  list<array{key: string, label: string, left: float|int}>  $balances
     * @return list<array{label: string, days: float, carried: bool}>
     */
    private function openingBalances(User $user, array $balances, HrLinkTransfer $transfer, User $actor): array
    {
        $carried = [];
        $year = LeaveDesk::today()->year;
        $custom = HrLeaveType::query()->pluck('key')->all();

        foreach ($balances as $balance) {
            $days = round((float) $balance['left'], 1);
            $known = LeaveType::tryFrom((string) $balance['key']) !== null || in_array($balance['key'], $custom, true);

            if ($known && $days > 0) {
                LeaveAdjustment::query()->forceCreate([
                    'user_id' => $user->id,
                    'year' => $year,
                    'type' => (string) $balance['key'],
                    'kind' => LeaveAdjustment::KIND_MANUAL,
                    'days' => $days,
                    'note' => mb_substr('Opening balance carried from '.$transfer->origin_name, 0, 190),
                    'status' => LeaveAdjustment::APPROVED,
                    'created_by' => $actor->id,
                ]);
            }

            $carried[] = ['label' => (string) $balance['label'], 'days' => $days, 'carried' => $known && $days > 0];
        }

        return $carried;
    }
}
