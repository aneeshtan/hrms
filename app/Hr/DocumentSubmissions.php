<?php

namespace App\Hr;

use App\Audit\AuditLogger;
use App\Documents\DocumentStore;
use App\Documents\InvalidDocument;
use App\Documents\MalwareScanner;
use App\Hr\Access\Scope;
use App\Models\HrDocumentSubmission;
use App\Models\User;
use App\Notifications\HrNotice;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Staff documents people send in themselves. The person holds the renewed passport or visa, so they upload the scan
 * and its expiry date; these are legal records, so nothing on their file changes until someone in HR has checked the
 * scan against the date. Approving files it as an HR upload would, replacing the one on file; declining says why.
 * A person holds one waiting copy of each kind, so sending another replaces the one still waiting.
 */
final class DocumentSubmissions
{
    /** How many waiting copies the HR Centre lists at once. */
    public const WAITING_SHOWN = 50;

    public function __construct(
        private readonly DocumentStore $store,
        private readonly MalwareScanner $scanner,
        private readonly EmployeeFiles $files,
        private readonly HrAccess $access,
        private readonly OwnRecord $ownRecord,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{kind: string, number?: string|null, expires_on?: string|null}  $input
     *
     * @throws InvalidDocument when the scan is refused.
     */
    public function submit(User $person, array $input, UploadedFile $scan): HrDocumentSubmission
    {
        $kind = DocumentKind::from($input['kind']);
        $this->scanner->assertClean((string) $scan->getRealPath());
        $stored = $this->store->storeUpload($scan, 'employee_document', null, $person);

        $submission = DB::transaction(function () use ($person, $kind, $input, $stored): HrDocumentSubmission {
            if ($kind !== DocumentKind::Other) {
                HrDocumentSubmission::query()->where('user_id', $person->id)->where('kind', $kind->value)
                    ->where('status', HrDocumentSubmission::WAITING)->get()->each->delete();
            }

            return HrDocumentSubmission::query()->create([
                'user_id' => $person->id,
                'kind' => $kind,
                'number' => ($input['number'] ?? '') === '' ? null : $input['number'],
                'expires_on' => ($input['expires_on'] ?? '') === '' ? null : $input['expires_on'],
                'document_id' => $stored->id,
                'status' => HrDocumentSubmission::WAITING,
            ]);
        });

        $this->audit->record('employee_document_submitted', $person, 'user', $person->id, null, [
            'kind' => $kind->value,
            'expires_on' => $submission->expires_on?->toDateString(),
        ]);

        foreach ($this->access->hrPeople(about: $person)->where('id', '!=', $person->id) as $member) {
            $member->notify(new HrNotice(
                HrNotice::DOCUMENT_SUBMITTED,
                $person->name.' sent a '.lcfirst($kind->label()).' to check',
                'Open the scan, check the date and approve or decline it.',
                route('hr.index').'#document-checks',
            ));
        }

        return $submission;
    }

    /**
     * Files the document on the person's record, replacing the one of that kind already there.
     *
     * @param  array{number?: string|null, expires_on?: string|null}  $corrected  What HR read on the scan, when it differs.
     *
     * @throws InvalidArgumentException with a reason fit to show.
     */
    public function approve(HrDocumentSubmission $submission, User $actor, array $corrected = []): void
    {
        $this->guard($submission, $actor);
        $person = $submission->user;

        DB::transaction(function () use ($submission, $actor, $corrected, $person): void {
            $this->files->saveDocument($person, [
                'kind' => $submission->kind->value,
                'number' => array_key_exists('number', $corrected) ? $corrected['number'] : $submission->number,
                'expires_on' => array_key_exists('expires_on', $corrected) ? $corrected['expires_on'] : $submission->expires_on?->toDateString(),
            ], $actor, $submission->scan);

            $submission->update(['status' => HrDocumentSubmission::APPROVED, 'decided_by' => $actor->id, 'decided_at' => now()]);
        });

        $person->notify(new HrNotice(
            HrNotice::DOCUMENT_DECIDED,
            'Your '.lcfirst($submission->kind->label()).' is on your file',
            'HR checked the copy you sent and filed it.',
            route('hr.index').'#documents',
        ));
    }

    /** @throws InvalidArgumentException with a reason fit to show. */
    public function decline(HrDocumentSubmission $submission, User $actor, string $reason): void
    {
        $this->guard($submission, $actor);
        $reason = mb_substr(trim($reason), 0, 255);

        if ($reason === '') {
            throw new InvalidArgumentException('Say why, so the person knows what to send instead.');
        }

        $submission->update(['status' => HrDocumentSubmission::DECLINED, 'decided_by' => $actor->id, 'decided_at' => now(), 'reason' => $reason]);
        $this->audit->record('employee_document_declined', $actor, 'user', $submission->user_id, null, ['kind' => $submission->kind->value]);

        $submission->user->notify(new HrNotice(
            HrNotice::DOCUMENT_DECIDED,
            'Your '.lcfirst($submission->kind->label()).' was not accepted',
            $reason.' Please send it again.',
            route('hr.index').'#documents',
        ));
    }

    /** The person takes back a copy HR has not checked yet. */
    public function withdraw(HrDocumentSubmission $submission, User $person): void
    {
        if ($submission->user_id !== $person->id || $submission->status !== HrDocumentSubmission::WAITING) {
            throw new InvalidArgumentException('That copy has already been checked.');
        }

        $submission->delete();
    }

    /** What is waiting for HR from the people a scope covers, oldest first. @return Collection<int, HrDocumentSubmission> */
    public function waiting(Scope $scope): Collection
    {
        return $scope->constrainByUser(HrDocumentSubmission::query()->where('status', HrDocumentSubmission::WAITING))
            ->with('user:id,name', 'user.employeeDocuments')->oldest('id')->limit(self::WAITING_SHOWN)->get();
    }

    /** A person's copies still waiting, and the ones declined in the last 30 days. @return Collection<int, HrDocumentSubmission> */
    public function mine(User $person): Collection
    {
        return HrDocumentSubmission::query()->where('user_id', $person->id)
            ->where(fn ($q) => $q->where('status', HrDocumentSubmission::WAITING)->orWhere('decided_at', '>=', now()->subDays(30)))
            ->latest('id')->get()
            // Only the latest copy of each kind counts: a declined one stops showing once a newer one is waiting or filed.
            ->unique(fn (HrDocumentSubmission $submission): string => $submission->kind === DocumentKind::Other ? 'other-'.$submission->id : $submission->kind->value)
            ->reject(fn (HrDocumentSubmission $submission): bool => $submission->status === HrDocumentSubmission::APPROVED)
            ->values();
    }

    private function guard(HrDocumentSubmission $submission, User $actor): void
    {
        if ($submission->status !== HrDocumentSubmission::WAITING) {
            throw new InvalidArgumentException('That copy has already been checked.');
        }

        if ($submission->user === null) {
            throw new InvalidArgumentException('That person is no longer on staff.');
        }

        if (! $this->access->managesPerson($actor, $submission->user)) {
            throw new InvalidArgumentException($submission->user->name.' is outside the people you look after.');
        }

        if (! $this->ownRecord->mayKeep($actor, $submission->user_id)) {
            throw new InvalidArgumentException('Someone else in HR checks a document you sent for your own file.');
        }
    }
}
