<?php

namespace Database\Factories;

use App\Hr\DocumentKind;
use App\Models\Document;
use App\Models\HrDocumentSubmission;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<HrDocumentSubmission> */
class HrDocumentSubmissionFactory extends Factory
{
    /** A passport a person sent in, waiting for HR. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'kind' => DocumentKind::Passport,
            'expires_on' => now()->addYears(5)->toDateString(),
            'document_id' => fn (array $attributes): string => $this->scan((int) $attributes['user_id'])->id,
            'status' => HrDocumentSubmission::WAITING,
        ];
    }

    /** A document row standing for a scan in the store, with no file behind it. */
    private function scan(int $uploaderId): Document
    {
        $id = (string) Str::uuid();
        $document = new Document;
        $document->forceFill([
            'id' => $id,
            'category' => 'employee_document',
            'disk' => config('hr.documents.disk'),
            'path' => 'employee_document/sample/'.$id.'.pdf',
            'original_name' => 'my_passport.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 100,
            'sha256' => hash('sha256', $id),
            'uploaded_by' => $uploaderId,
        ])->save();

        return $document;
    }
}
