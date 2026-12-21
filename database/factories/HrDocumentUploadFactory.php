<?php

namespace Database\Factories;

use App\Hr\DocumentKind;
use App\Models\Document;
use App\Models\HrDocumentUpload;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<HrDocumentUpload> */
class HrDocumentUploadFactory extends Factory
{
    /** A staged passport scan with no person matched yet. @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'batch' => (string) Str::uuid(),
            'uploaded_by' => User::factory(),
            'document_id' => fn (array $attributes): string => $this->scan((int) $attributes['uploaded_by'])->id,
            'user_id' => null,
            'kind' => DocumentKind::Passport,
            'expires_on' => null,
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
            'original_name' => 'sample_passport.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 100,
            'sha256' => hash('sha256', $id),
            'uploaded_by' => $uploaderId,
        ])->save();

        return $document;
    }
}
