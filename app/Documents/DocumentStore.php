<?php

namespace App\Documents;

use App\Audit\AuditLogger;
use App\Models\Document;
use App\Models\User;
use finfo;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Private document storage. The file type is detected from content, never from the client's name or MIME header,
 * and stored paths are random so nothing about the person appears on disk.
 */
final class DocumentStore
{
    public function __construct(
        private readonly FilesystemManager $filesystems,
        private readonly AuditLogger $audit,
    ) {}

    public function storeUpload(UploadedFile $file, string $category, ?Model $documentable = null, ?User $uploader = null): Document
    {
        if (! $file->isValid() || $file->getRealPath() === false) {
            throw InvalidDocument::uploadFailed();
        }

        $size = $file->getSize();
        if ($size === false || $size > $this->maxBytes()) {
            throw InvalidDocument::tooLarge($this->maxBytes());
        }

        $contents = file_get_contents($file->getRealPath());
        if ($contents === false) {
            throw InvalidDocument::uploadFailed();
        }

        return $this->storeContents($contents, $category, $file->getClientOriginalName(), $documentable, $uploader);
    }

    public function storeContents(string $contents, string $category, string $originalName, ?Model $documentable = null, ?User $uploader = null): Document
    {
        if (! array_key_exists($category, config('hr.documents.category_permissions'))) {
            throw new InvalidArgumentException("Unknown document category [{$category}].");
        }

        $size = strlen($contents);
        if ($size === 0) {
            throw InvalidDocument::empty();
        }
        if ($size > $this->maxBytes()) {
            throw InvalidDocument::tooLarge($this->maxBytes());
        }

        [$mime, $extension] = $this->detectType($contents, $category, $originalName);

        $id = (string) Str::uuid();
        $path = sprintf('%s/%s/%s.%s', $category, now()->format('Y/m'), $id, $extension);

        if (! $this->disk()->put($path, $contents)) {
            throw new RuntimeException('The document could not be stored.');
        }

        try {
            $document = new Document;
            $document->forceFill([
                'id' => $id,
                'documentable_type' => $documentable?->getMorphClass(),
                'documentable_id' => $documentable?->getKey(),
                'category' => $category,
                'disk' => config('hr.documents.disk'),
                'path' => $path,
                'original_name' => $this->safeName($originalName, $extension),
                'mime_type' => $mime,
                'size_bytes' => $size,
                'sha256' => hash('sha256', $contents),
                'uploaded_by' => $uploader?->id,
            ])->save();
        } catch (Throwable $e) {
            $this->disk()->delete($path);

            throw $e;
        }

        $this->audit->record('document_stored', $uploader, 'document', $id, context: ['category' => $category, 'size_bytes' => $size]);

        return $document;
    }

    /** Callers must authorize the "view-document" ability first. */
    public function download(Document $document, User $user): StreamedResponse
    {
        $this->audit->record('document_downloaded', $user, 'document', $document->id, context: ['category' => $document->category]);

        return $this->filesystems->disk($document->disk)->download($document->path, $document->original_name, [
            'Content-Type' => $document->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * The document shown in a viewer on our own pages: inline, framable only by this site. Not sandboxed, because a
     * browser will not render a PDF inside a sandboxed frame. Callers must authorize the "view-document" ability first.
     */
    public function inline(Document $document, User $user): StreamedResponse
    {
        $this->audit->record('document_viewed', $user, 'document', $document->id, context: ['category' => $document->category]);

        return response()->stream(function () use ($document): void {
            $stream = $this->filesystems->disk($document->disk)->readStream($document->path);
            fpassthru($stream);
            fclose($stream);
        }, 200, [
            'Content-Type' => $document->mime_type,
            'Content-Disposition' => 'inline; filename="'.addcslashes($document->original_name, '"\\').'"',
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; frame-ancestors 'self'",
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * The type read from the content. PDF, JPG and PNG are accepted everywhere; Word, Excel, RTF, text and CSV only in
     * the categories config lists. An Office file some programs save in a form the detector reports as a plain ZIP or
     * OLE container is accepted when its name says Word or Excel and its content has that format's own parts.
     *
     * @return array{0: string, 1: string}
     */
    private function detectType(string $contents, string $category, string $originalName): array
    {
        $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->buffer($contents);
        $allowed = config('hr.documents.allowed_mime_types');
        if (isset($allowed[$mime])) {
            return [$mime, $allowed[$mime]];
        }

        if (! in_array($category, config('hr.documents.office_categories', []), true)) {
            throw InvalidDocument::unsupportedType();
        }

        $office = config('hr.documents.office_mime_types', []);
        if (isset($office[$mime])) {
            return [$mime, $office[$mime]];
        }

        $named = Str::lower(pathinfo($originalName, PATHINFO_EXTENSION));
        $types = array_flip($office);
        $isZip = str_starts_with($contents, "PK\x03\x04");
        $isOle = str_starts_with($contents, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1");
        $matches = match ($named) {
            'docx' => $isZip && str_contains($contents, 'word/'),
            'xlsx' => $isZip && str_contains($contents, 'xl/'),
            'doc', 'xls' => $isOle,
            default => false,
        };
        if (! $matches) {
            throw InvalidDocument::unsupportedType();
        }

        return [$types[$named], $named];
    }

    private function safeName(string $originalName, string $extension): string
    {
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', '', basename($originalName)));
        $stem = pathinfo($name, PATHINFO_FILENAME);

        return Str::limit($stem === '' ? 'document' : $stem, 200, '').'.'.$extension;
    }

    private function disk(): Filesystem
    {
        return $this->filesystems->disk(config('hr.documents.disk'));
    }

    private function maxBytes(): int
    {
        return (int) config('hr.documents.max_bytes');
    }
}
