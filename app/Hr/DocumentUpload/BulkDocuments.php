<?php

namespace App\Hr\DocumentUpload;

use App\Audit\AuditLogger;
use App\Documents\DocumentStore;
use App\Documents\InvalidDocument;
use App\Documents\MalwareScanner;
use App\Hr\DocumentKind;
use App\Hr\EmployeeFiles;
use App\Hr\HrAccess;
use App\Hr\OwnRecord;
use App\Models\EmployeeProfile;
use App\Models\HrDocumentUpload;
use App\Models\User;
use App\Team\Departments;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Staff document scans uploaded many at a time. Each file is checked and kept in the private document store exactly as
 * a single upload is, then waits as a staged row until HR confirms whose it is, what kind and when it expires; filing
 * it creates the same employee document a single upload does. Once the People area is open to everyone, nobody files documents on their own record here.
 */
final class BulkDocuments
{
    /** The most files taken in one go. */
    public const MAX_FILES = 50;

    /** Staged files left unfiled this many days are deleted. */
    public const KEEP_DAYS = 2;

    /** The file types taken, as with a single upload. */
    public const EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png'];

    /** The words read as a document kind, with separators removed and lower-cased; any other word means "other". */
    public const KIND_WORDS = [
        'passport' => DocumentKind::Passport,
        'pp' => DocumentKind::Passport,
        'visa' => DocumentKind::Visa,
        'residence' => DocumentKind::Visa,
        'eid' => DocumentKind::EmiratesId,
        'emiratesid' => DocumentKind::EmiratesId,
        'labour' => DocumentKind::LabourCard,
        'labor' => DocumentKind::LabourCard,
        'labourcard' => DocumentKind::LabourCard,
        'laborcard' => DocumentKind::LabourCard,
        'insurance' => DocumentKind::MedicalInsurance,
        'medical' => DocumentKind::MedicalInsurance,
        'medicalinsurance' => DocumentKind::MedicalInsurance,
        'other' => DocumentKind::Other,
    ];

    public function __construct(
        private readonly DocumentStore $store,
        private readonly MalwareScanner $scanner,
        private readonly EmployeeFiles $files,
        private readonly AuditLogger $audit,
        private readonly OwnRecord $ownRecord,
        private readonly HrAccess $access,
    ) {}

    /** Every kind but "other" needs an expiry date. */
    public static function needsExpiry(DocumentKind $kind): bool
    {
        return $kind !== DocumentKind::Other;
    }

    /**
     * Checks and keeps each file, then stages it with what its name says.
     *
     * @param  list<UploadedFile>  $uploads
     * @return array{staged: int, refused: list<string>}
     */
    public function stage(array $uploads, User $actor): array
    {
        $batch = (string) Str::uuid();
        $people = $this->people($actor);
        $staged = 0;
        $refused = [];

        foreach ($uploads as $upload) {
            $name = $upload->getClientOriginalName();

            if (! in_array(Str::lower($upload->getClientOriginalExtension()), self::EXTENSIONS, true)) {
                $refused[] = $name.': only PDF, JPG or PNG files are taken.';

                continue;
            }

            try {
                $this->scanner->assertClean((string) $upload->getRealPath());
                $stored = $this->store->storeUpload($upload, 'employee_document', null, $actor);
            } catch (InvalidDocument $invalid) {
                $refused[] = $name.': '.$invalid->getMessage();

                continue;
            }

            $match = $this->match($name, $people);
            HrDocumentUpload::query()->create([
                'batch' => $batch,
                'uploaded_by' => $actor->id,
                'document_id' => $stored->id,
                'user_id' => $match['user_id'],
                'kind' => $match['kind'],
                'expires_on' => $match['expires_on'],
                'note' => $match['user_id'] !== null && ! $this->ownRecord->mayKeep($actor, $match['user_id']) ? $this->ownRecordNote() : $match['note'],
            ]);
            $staged++;
        }

        $this->audit->record('employee_documents_staged', $actor, context: ['batch' => $batch, 'staged' => $staged, 'refused' => count($refused)]);

        return ['staged' => $staged, 'refused' => $refused];
    }

    /**
     * Reads a file name of the form `<employee no. or email name>_<kind>[_<expiry YYYY-MM-DD>].<ext>`, with `_`, `-` or a
     * space between the parts, in any case. Without a list of people it reads against everyone on staff; staging
     * passes only the people the HR person looks after, so a scan never lands on someone else's file.
     *
     * @param  array{numbers: array<string, int>, emails: array<string, list<int>>}|null  $people
     * @return array{user_id: int|null, kind: DocumentKind, expires_on: string|null, note: string|null}
     */
    public function match(string $fileName, ?array $people = null): array
    {
        $people ??= $this->people();
        $stem = trim(pathinfo($fileName, PATHINFO_FILENAME));
        $notes = [];
        $expiresOn = null;

        if (preg_match('/^(.*?)[_\-\s]+(\d{4})-(\d{2})-(\d{2})$/', $stem, $date) === 1) {
            $stem = $date[1];

            if (checkdate((int) $date[3], (int) $date[4], (int) $date[2])) {
                $expiresOn = $date[2].'-'.$date[3].'-'.$date[4];
            } else {
                $notes[] = 'The date in the name is not a real day.';
            }
        }

        /** @var list<array{0: string, 1: int}> $parts */
        $parts = preg_split('/[_\-\s]+/', $stem, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_OFFSET_CAPTURE) ?: [];
        $count = count($parts);
        $kind = DocumentKind::Other;
        $identityParts = $count;
        $unknownKind = null;

        if ($count >= 3 && isset(self::KIND_WORDS[Str::lower($parts[$count - 2][0].$parts[$count - 1][0])])) {
            $kind = self::KIND_WORDS[Str::lower($parts[$count - 2][0].$parts[$count - 1][0])];
            $identityParts = $count - 2;
        } elseif ($count >= 2 && isset(self::KIND_WORDS[Str::lower($parts[$count - 1][0])])) {
            $kind = self::KIND_WORDS[Str::lower($parts[$count - 1][0])];
            $identityParts = $count - 1;
        } elseif ($count >= 2) {
            $wholeName = $this->wholeNameMatch($stem, $people);

            if ($wholeName !== null) {
                return ['user_id' => $wholeName, 'kind' => DocumentKind::Other, 'expires_on' => $expiresOn, 'note' => $notes === [] ? null : implode(' ', $notes)];
            }

            $unknownKind = $parts[$count - 1][0];
            $identityParts = $count - 1;
            $notes[] = 'The kind "'.$unknownKind.'" is not one we know, so it is taken as other document.';
        }

        $identity = $identityParts > 0
            ? Str::lower(substr($stem, 0, $parts[$identityParts - 1][1] + strlen($parts[$identityParts - 1][0])))
            : '';
        $userId = $people['numbers'][$identity] ?? null;

        if ($userId === null && $identity !== '') {
            $byEmail = $people['emails'][$identity] ?? [];

            if (count($byEmail) === 1) {
                $userId = $byEmail[0];
            } elseif (count($byEmail) > 1) {
                $notes[] = 'More than one person has an email starting "'.$identity.'@". Pick the person.';
            }
        }

        if ($userId !== null && $unknownKind !== null) {
            $notes[] = 'Check the person: the name was read as "'.$identity.'".';
        }

        if ($userId === null && $notes === []) {
            $notes[] = $identity === ''
                ? 'The name does not say whose document it is. Pick the person.'
                : 'No one has the employee number or email name "'.$identity.'". Pick the person.';
        }

        return ['user_id' => $userId, 'kind' => $kind, 'expires_on' => $expiresOn, 'note' => $notes === [] ? null : implode(' ', $notes)];
    }

    /**
     * Files each staged row that is complete, with the values HR set on the review table. A row still missing the
     * person or the expiry date, or on HR's own record, stays with a note saying why.
     *
     * @param  array<int|string, array{user_id?: int|string|null, kind: string, expires_on?: string|null, number?: string|null}>  $rows
     * @return array{filed: int, left: int}
     */
    public function file(array $rows, User $actor): array
    {
        $named = array_values(array_filter(array_map(fn (array $row): int => (int) ($row['user_id'] ?? 0), $rows)));
        $staffIds = $this->access->managed($actor)->constrainUsers(Departments::staff(User::query()))->whereIn('users.id', $named)->pluck('users.id')->all();
        $people = User::query()->whereIn('id', $named)->get()->keyBy('id');
        $filed = 0;
        $left = 0;

        $ids = $this->stagedFor($actor)->whereIn('id', array_keys($rows))->orderBy('id')->pluck('id');

        foreach ($ids as $id) {
            $outcome = DB::transaction(function () use ($id, $rows, $actor, $people, $staffIds): string {
                $upload = $this->stagedFor($actor)->whereKey($id)->lockForUpdate()->with('document')->first();

                if ($upload === null) {
                    return 'gone';
                }

                $row = $rows[$upload->id];
                $userId = (int) ($row['user_id'] ?? 0);
                $upload->fill([
                    'user_id' => $userId > 0 ? $userId : null,
                    'kind' => DocumentKind::from($row['kind']),
                    'expires_on' => ($row['expires_on'] ?? '') === '' ? null : $row['expires_on'],
                    'number' => trim((string) ($row['number'] ?? '')) === '' ? null : trim((string) $row['number']),
                ]);
                $person = $people->get($userId);

                $problem = match (true) {
                    $person === null, ! in_array($person->id, $staffIds, true) => 'Pick the person.',
                    ! $this->ownRecord->mayKeep($actor, $person) => $this->ownRecordNote(),
                    self::needsExpiry($upload->kind) && $upload->expires_on === null => 'Add the expiry date: a '.lcfirst($upload->kind->label()).' needs one.',
                    default => null,
                };

                if ($problem !== null) {
                    $upload->note = $problem;
                    $upload->save();

                    return 'left';
                }

                $this->files->saveDocument($person, [
                    'kind' => $upload->kind->value,
                    'number' => $upload->number,
                    'expires_on' => $upload->expires_on?->toDateString(),
                ], $actor, $upload->document);
                $upload->delete();

                return 'filed';
            });

            $filed += $outcome === 'filed' ? 1 : 0;
            $left += $outcome === 'left' ? 1 : 0;
        }

        return ['filed' => $filed, 'left' => $left + $this->stagedFor($actor)->whereNotIn('id', array_keys($rows))->count()];
    }

    /** Deletes a staged scan without filing it. Nothing happens if it was filed or deleted meanwhile. */
    public function discard(HrDocumentUpload $upload, User $actor): void
    {
        $removed = $this->removeLocked(HrDocumentUpload::query()->whereKey($upload->id));

        if ($removed) {
            $this->audit->record('employee_document_upload_discarded', $actor, 'document', $upload->document_id, context: ['batch' => $upload->batch]);
        }
    }

    /**
     * Deletes the scans staged more than KEEP_DAYS ago and never filed, whoever uploaded them. Each row is locked while
     * it goes, so a scan being filed at that moment is either filed first (and then not here) or pruned first (and then
     * not filed). Returns how many.
     */
    public function prune(): int
    {
        $cutoff = now()->subDays(self::KEEP_DAYS);
        $pruned = 0;

        foreach (HrDocumentUpload::query()->where('created_at', '<', $cutoff)->orderBy('id')->pluck('id') as $id) {
            $pruned += $this->removeLocked(HrDocumentUpload::query()->whereKey($id)->where('created_at', '<', $cutoff)) ? 1 : 0;
        }

        return $pruned;
    }

    /** @return Collection<int, HrDocumentUpload> */
    public function staged(User $actor): Collection
    {
        return $this->stagedFor($actor)->with(['document', 'user'])->orderBy('id')->get();
    }

    /** @return Builder<HrDocumentUpload> */
    private function stagedFor(User $actor): Builder
    {
        return HrDocumentUpload::query()->where('uploaded_by', $actor->id);
    }

    /**
     * Locks the staged row the query finds and deletes it with its scan, unless it is gone by then (filed or removed
     * by someone else). Returns whether it was deleted here.
     *
     * @param  Builder<HrDocumentUpload>  $query
     */
    private function removeLocked(Builder $query): bool
    {
        $path = DB::transaction(function () use ($query): array|false {
            $upload = $query->lockForUpdate()->with('document')->first();

            if ($upload === null) {
                return false;
            }

            $document = $upload->document;
            $upload->delete();

            if ($document === null || $document->documentable_id !== null) {
                return [];
            }

            $document->delete();

            return [$document->disk, $document->path];
        });

        if ($path === false) {
            return false;
        }

        if ($path !== []) {
            Storage::disk($path[0])->delete($path[1]);
        }

        return true;
    }

    /**
     * The person whose employee number or email name is the whole file name, read as written and with its separators
     * as a dot, dash, underscore or nothing, so "mary-jane" is Mary-Jane rather than Mary's "jane" document.
     *
     * @param  array{numbers: array<string, int>, emails: array<string, list<int>>}  $people
     */
    private function wholeNameMatch(string $stem, array $people): ?int
    {
        $lower = Str::lower($stem);
        $candidates = [$lower];

        foreach (['.', '-', '_', ''] as $separator) {
            $candidates[] = (string) preg_replace('/[_\-\s]+/', $separator, $lower);
        }

        foreach (array_unique($candidates) as $candidate) {
            if (isset($people['numbers'][$candidate])) {
                return $people['numbers'][$candidate];
            }

            if (count($people['emails'][$candidate] ?? []) === 1) {
                return $people['emails'][$candidate][0];
            }
        }

        return null;
    }

    private function ownRecordNote(): string
    {
        return 'This is your own record. Ask another HR holder to file it.';
    }

    /**
     * Staff employee numbers and email names, lower-cased, to read file names against: the people the HR person
     * looks after, or everyone on staff when no one is named.
     *
     * @return array{numbers: array<string, int>, emails: array<string, list<int>>}
     */
    private function people(?User $actor = null): array
    {
        $query = Departments::staff(User::query());
        $staff = ($actor === null ? $query : $this->access->managed($actor)->constrainUsers($query))->get(['users.id', 'users.email']);
        $numbers = EmployeeProfile::query()->whereIn('user_id', $staff->pluck('id'))->whereNotNull('employee_no')->pluck('user_id', 'employee_no');
        $emails = [];

        foreach ($staff as $person) {
            $emails[Str::lower(Str::before((string) $person->email, '@'))][] = $person->id;
        }

        return [
            'numbers' => $numbers->mapWithKeys(fn (int|string $userId, int|string $number): array => [Str::lower((string) $number) => (int) $userId])->all(),
            'emails' => $emails,
        ];
    }
}
