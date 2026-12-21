<?php

namespace App\Hr;

use App\Audit\AuditLogger;
use App\Branding\Branding;
use App\Models\HrLetter;
use App\Models\User;
use App\Notifications\HrNotice;
use App\Security\PublicDomain;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * HR letters: a person asks, HR checks the drafted text, fills in what the system does not know (the salary) and
 * issues it. An issued letter carries a reference and a verification code and is downloaded as a PDF. A code is
 * checked by HR on the HR Centre page, and by anyone on the public domain's /letter-check page, whose address the
 * letter prints when a public domain is set. Square brackets in a draft mark what HR still has to fill in, and a
 * letter cannot be issued while any remain. A salary certificate prints pay, so only HR whose access includes the
 * person's pay is told about it, issues it or downloads it; the person always downloads their own.
 */
final class Letters
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly HrAccess $access,
    ) {}

    /**
     * @param  array{type: string, addressed_to?: string|null, purpose?: string|null}  $input
     */
    public function request(User $person, array $input, User $actor): HrLetter
    {
        $letter = $person->hrLetters()->create([
            'type' => $input['type'],
            'addressed_to' => $input['addressed_to'] ?? null,
            'purpose' => $input['purpose'] ?? null,
            'status' => HrLetter::REQUESTED,
            'created_by' => $actor->id,
        ]);

        $this->audit->record('hr_letter_requested', $actor, 'hr_letter', $letter->id, null, ['user_id' => $person->id, 'type' => $letter->type->value]);

        foreach ($this->toldAbout($letter, $person)->where('id', '!=', $actor->id) as $member) {
            $member->notify(new HrNotice(
                HrNotice::LETTER_REQUESTED,
                $letter->type->label().' asked for by '.$person->name,
                trim(($letter->addressed_to ? 'To '.$letter->addressed_to.'. ' : '').($letter->purpose ?? '')) ?: 'Check the text and issue it on HR Centre.',
                route('hr.index').'#letters',
            ));
        }

        return $letter;
    }

    /** The text HR starts from, built from the employee file. */
    public function draft(HrLetter $letter): string
    {
        $person = $letter->user;
        $profile = $person->employeeProfile;
        $name = $person->name;
        $title = trim((string) ($person->staffProfile?->job_title ?? '')) ?: ($person->role?->label() ?? '[job title]');
        $joined = ($profile?->joined_on ?? $person->staffProfile?->joined_on)?->format('j F Y') ?? '[joining date]';
        $passport = $person->employeeDocuments->first(fn ($document): bool => $document->kind === DocumentKind::Passport)?->number;
        $details = ($profile?->nationality ? ', '.$profile->nationality.' national' : '')
            .($passport ? ', holder of passport no. '.$passport : '');
        $who = $name.$details.($details === '' ? '' : ',');
        $company = app(Branding::class)->organisationName();

        return match ($letter->type) {
            LetterType::SalaryCertificate => "This is to certify that {$who} has been employed with {$company} since {$joined} and currently holds the position of {$title}.\n\n"
                ."Their total monthly salary is [currency and amount] ([amount in words]).\n\n"
                ."This certificate is issued at the employee's request".($letter->purpose ? ' for '.rtrim($letter->purpose, '.') : '').', without any liability on the part of the company.',
            LetterType::Employment => "This is to certify that {$who} has been employed with {$company} since {$joined} and currently holds the position of {$title}.\n\n"
                ."This letter is issued at the employee's request".($letter->purpose ? ' for '.rtrim($letter->purpose, '.') : '').', without any liability on the part of the company.',
            LetterType::Experience => "This is to certify that {$who} was employed with {$company} from {$joined} to ".($profile?->left_on?->format('j F Y') ?? '[last working day]')." in the position of {$title}.\n\n"
                ."During this time we found them to be [a short, factual remark on their work].\n\n"
                .'We wish them every success in their future career.',
            LetterType::Noc => "This is to certify that {$who} has been employed with {$company} since {$joined} in the position of {$title}.\n\n"
                .'The company has no objection to '.($letter->purpose ? rtrim($letter->purpose, '.') : '[what the employee intends to do]').".\n\n"
                ."This certificate is issued at the employee's request, without any liability on the part of the company.",
        };
    }

    public function issue(HrLetter $letter, string $body, User $actor): HrLetter
    {
        $this->assertOpen($letter, $actor);

        if (preg_match('/\[[^\]]*\]/', $body) === 1) {
            throw new LeaveDenied('Fill in or remove the parts in [square brackets] before issuing the letter.');
        }

        $issuedAt = now();
        $letter->update([
            'status' => HrLetter::ISSUED,
            'body' => trim($body),
            'reference' => 'HR-'.$issuedAt->format('Y').'-'.str_pad((string) $letter->id, 4, '0', STR_PAD_LEFT),
            'code' => strtoupper(Str::random(12)),
            'decided_by' => $actor->id,
            'issued_at' => $issuedAt,
        ]);

        $this->audit->record('hr_letter_issued', $actor, 'hr_letter', $letter->id, null, ['user_id' => $letter->user_id, 'type' => $letter->type->value, 'reference' => $letter->reference]);
        $this->tell($letter, $actor, 'Your '.lcfirst($letter->type->label()).' is ready', 'Download it from HR Centre. Reference '.$letter->reference.'.');

        return $letter;
    }

    public function decline(HrLetter $letter, string $note, User $actor): HrLetter
    {
        $this->assertOpen($letter, $actor);

        $letter->update(['status' => HrLetter::DECLINED, 'decided_by' => $actor->id, 'decision_note' => $note]);
        $this->audit->record('hr_letter_declined', $actor, 'hr_letter', $letter->id, null, ['user_id' => $letter->user_id, 'type' => $letter->type->value]);
        $this->tell($letter, $actor, 'Your '.lcfirst($letter->type->label()).' was declined', $note);

        return $letter;
    }

    /** The person downloads their own issued letter; HR downloads the issued letters of the people they may handle. */
    public function canDownload(User $actor, HrLetter $letter): bool
    {
        return $letter->isIssued() && ($letter->user_id === $actor->id || $this->mayHandle($actor, $letter));
    }

    /** Whether this HR person looks after the letter's person and, for a letter that prints pay, sees their pay. */
    public function mayHandle(User $actor, HrLetter $letter): bool
    {
        return $letter->user !== null
            && $this->access->managesPerson($actor, $letter->user)
            && (! self::showsPay($letter) || $this->access->seesPayOf($actor, $letter->user));
    }

    /** Whether the letter prints the person's pay. */
    public static function showsPay(HrLetter $letter): bool
    {
        return $letter->type === LetterType::SalaryCertificate;
    }

    /**
     * Who is told a letter was asked for: the person's HR; for a letter that prints pay only those of them who see the
     * person's pay, or HR for the whole group when none does.
     *
     * @return Collection<int, User>
     */
    private function toldAbout(HrLetter $letter, User $person): Collection
    {
        $hr = $this->access->hrPeople(about: $person);

        if (! self::showsPay($letter)) {
            return $hr;
        }

        $withPay = $hr->filter(fn (User $member): bool => $this->access->seesPayOf($member, $person))->values();

        return $withPay->isNotEmpty()
            ? $withPay
            : $this->access->hrPeople()->filter(fn (User $member): bool => $this->access->managesGroup($member))->values();
    }

    /** The issued letter a verification code belongs to, however it was typed. */
    public function verify(string $code): ?HrLetter
    {
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');

        return $code === '' ? null : HrLetter::query()->where('code', $code)->where('status', HrLetter::ISSUED)->with('user:id,name', 'decider:id,name')->first();
    }

    public function pdf(HrLetter $letter): string
    {
        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('isPhpEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml(view('hr.letter', [
            'letter' => $letter,
            'paragraphs' => preg_split('/\R{2,}/', (string) $letter->body) ?: [],
            'checkAddress' => PublicDomain::host() === null ? null : preg_replace('#^https://#', '', PublicDomain::url('letter-check.show')),
            'address' => app(Branding::class)->organisationAddress(),
        ])->render());
        $dompdf->setPaper('A4');
        $dompdf->render();

        return (string) $dompdf->output();
    }

    private function assertOpen(HrLetter $letter, User $actor): void
    {
        if (! $this->access->manages($actor)) {
            throw new LeaveDenied('Only HR issues letters.');
        }

        if ($letter->user === null || ! $this->access->managesPerson($actor, $letter->user)) {
            throw new LeaveDenied('This letter is for someone the HR of another part of the group looks after.');
        }

        if (! $this->mayHandle($actor, $letter)) {
            throw new LeaveDenied('A salary certificate shows pay, and your HR access does not include pay. HR whose access includes pay issues it.');
        }

        // The person a letter is about never issues or declines it, HR or not.
        if ($letter->user_id === $actor->id) {
            throw new LeaveDenied('Someone else in HR, or an administrator, issues your own letter.');
        }

        if ($letter->status !== HrLetter::REQUESTED) {
            throw new LeaveDenied('This letter was already '.$letter->status.'.');
        }
    }

    private function tell(HrLetter $letter, User $actor, string $title, string $body): void
    {
        if ($letter->user_id !== $actor->id) {
            $letter->user?->notify(new HrNotice(HrNotice::LETTER_DECIDED, $title, $body, route('hr.index').'#my-letters'));
        }
    }
}
