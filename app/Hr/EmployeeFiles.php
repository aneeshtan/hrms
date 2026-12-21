<?php

namespace App\Hr;

use App\Audit\AuditLogger;
use App\Documents\DocumentStore;
use App\Documents\MalwareScanner;
use App\Models\Document;
use App\Models\EmployeeDocument;
use App\Models\EmployeeProfile;
use App\Models\User;
use App\Notifications\HrNotice;
use Illuminate\Http\UploadedFile;

/**
 * Employee files and staff documents. HR keeps the whole file; a person keeps only their own private phone and
 * emergency contact. Every change is audited without the encrypted values.
 */
final class EmployeeFiles
{
    /** What HR may set on a file. */
    public const HR_FIELDS = ['employee_no', 'joined_on', 'probation_ends_on', 'probation_outcome', 'date_of_birth', 'nationality', 'annual_leave_days', 'left_on', 'exit_reason', 'exit_type', 'resigned_on', 'rehire_eligible', 'buddy_id'];

    /** What a person may set on their own file. */
    public const OWN_FIELDS = ['personal_phone', 'emergency_contact'];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly DocumentStore $store,
        private readonly MalwareScanner $scanner,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  list<string>  $fields  HR_FIELDS, OWN_FIELDS or both.
     */
    public function save(User $person, array $input, array $fields, User $actor): EmployeeProfile
    {
        $profile = EmployeeProfile::query()->firstOrNew(['user_id' => $person->id]);
        $before = $this->facts($profile);

        foreach ($fields as $field) {
            if (array_key_exists($field, $input)) {
                $profile->{$field} = $input[$field] === '' ? null : $input[$field];
            }
        }

        // A new probation end date is warned about afresh.
        if ($profile->isDirty('probation_ends_on')) {
            $profile->probation_alerted_on = null;
        }

        // A new last working day is warned about afresh.
        if ($profile->isDirty('left_on')) {
            $profile->exit_alerted_on = null;
        }

        $newBuddy = $profile->isDirty('buddy_id') && $profile->buddy_id !== null && $profile->buddy_id !== $actor->id
            ? User::query()->find($profile->buddy_id)
            : null;

        $profile->save();
        $newBuddy?->notify(new HrNotice(
            HrNotice::BUDDY_NAMED,
            'You are '.$person->name.'\'s buddy',
            'Help them settle in during their first weeks: introductions, how things work, who to ask.',
            route('hr.index'),
        ));
        $this->audit->record('employee_file_saved', $actor, 'user', $person->id, $before, $this->facts($profile));

        return $profile;
    }

    /**
     * Records a document. A person holds one of each kind, so a new passport replaces the old one; "other" documents
     * are kept side by side. A scan (PDF, JPG or PNG) is checked for malware and kept in the private document store; a
     * scan already checked and stored (a bulk upload waiting to be filed) is attached as it is.
     *
     * @param  array{kind: string, number?: string|null, expires_on?: string|null}  $input
     */
    public function saveDocument(User $person, array $input, User $actor, UploadedFile|Document|null $scan = null): EmployeeDocument
    {
        $kind = DocumentKind::from($input['kind']);
        $document = $kind === DocumentKind::Other
            ? new EmployeeDocument(['user_id' => $person->id, 'kind' => $kind])
            : EmployeeDocument::query()->firstOrNew(['user_id' => $person->id, 'kind' => $kind->value]);

        $document->fill([
            'number' => ($input['number'] ?? '') === '' ? null : $input['number'],
            'expires_on' => ($input['expires_on'] ?? '') === '' ? null : $input['expires_on'],
            'alert_stage' => null,
            'created_by' => $actor->id,
        ])->save();

        if ($scan instanceof Document) {
            $scan->forceFill(['documentable_type' => $document->getMorphClass(), 'documentable_id' => $document->getKey()])->save();
            $document->update(['document_id' => $scan->id]);
        } elseif ($scan !== null) {
            $this->scanner->assertClean((string) $scan->getRealPath());
            $stored = $this->store->storeUpload($scan, 'employee_document', $document, $actor);
            $document->update(['document_id' => $stored->id]);
        }

        $this->audit->record('employee_document_saved', $actor, 'user', $person->id, null, [
            'kind' => $kind->value,
            'scan' => $scan !== null,
            'expires_on' => $document->expires_on?->toDateString(),
        ]);

        return $document;
    }

    public function removeDocument(EmployeeDocument $document, User $actor): void
    {
        $this->audit->record('employee_document_removed', $actor, 'user', $document->user_id, [
            'kind' => $document->kind->value,
            'expires_on' => $document->expires_on?->toDateString(),
        ]);
        $document->delete();
    }

    /** @return array<string, mixed> */
    private function facts(EmployeeProfile $profile): array
    {
        $facts = [];

        foreach (self::HR_FIELDS as $field) {
            $value = $profile->{$field};
            $facts[$field] = $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value;
        }

        return $facts + ['private_contact_set' => $profile->personal_phone !== null || $profile->emergency_contact !== null];
    }
}
