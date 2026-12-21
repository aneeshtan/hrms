<?php

namespace Tests\Feature\Documents;

use App\Documents\DocumentStore;
use App\Documents\InvalidDocument;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\TestCase;

class DocumentStoreTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const PDF = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n";

    public function test_stores_a_pdf_under_a_random_private_path_with_its_checksum(): void
    {
        Storage::fake('documents');

        $document = $this->app->make(DocumentStore::class)->storeContents(self::PDF, 'employee_document', 'Sample Person passport.pdf');

        Storage::disk('documents')->assertExists($document->path);
        $this->assertMatchesRegularExpression('#^employee_document/\d{4}/\d{2}/[0-9a-f-]{36}\.pdf$#', $document->path);
        $this->assertSame('application/pdf', $document->mime_type);
        $this->assertSame('Sample Person passport.pdf', $document->original_name);
        $this->assertSame(strlen(self::PDF), $document->size_bytes);
        $this->assertSame(hash('sha256', Storage::disk('documents')->get($document->path)), $document->sha256);
    }

    public function test_file_type_comes_from_the_content_not_the_name(): void
    {
        Storage::fake('documents');
        $this->expectExceptionObject(InvalidDocument::unsupportedType());

        try {
            $this->app->make(DocumentStore::class)->storeContents('<html><script>alert(1)</script></html>', 'employee_document', 'invoice.pdf');
        } finally {
            $this->assertDatabaseCount('documents', 0);
            Storage::disk('documents')->assertDirectoryEmpty('/');
        }
    }

    public function test_uploaded_file_is_stored_with_the_extension_of_its_real_type(): void
    {
        Storage::fake('documents');
        $upload = UploadedFile::fake()->createWithContent('passport.pdf', self::pngBytes());

        $document = $this->app->make(DocumentStore::class)->storeUpload($upload, 'employee_document');

        $this->assertSame('image/png', $document->mime_type);
        $this->assertStringEndsWith('.png', $document->path);
        $this->assertSame('passport.png', $document->original_name);
    }

    public function test_rejects_files_over_the_size_limit(): void
    {
        Storage::fake('documents');
        config(['hr.documents.max_bytes' => 1024 * 1024]);

        $this->expectExceptionObject(InvalidDocument::tooLarge(1024 * 1024));

        $this->app->make(DocumentStore::class)->storeContents(self::PDF.str_repeat('0', 1024 * 1024), 'employee_document', 'statement.pdf');
    }

    public function test_rejects_empty_files(): void
    {
        Storage::fake('documents');

        $this->expectExceptionObject(InvalidDocument::empty());

        $this->app->make(DocumentStore::class)->storeContents('', 'employee_document', 'statement.pdf');
    }

    public function test_rejects_categories_without_a_download_permission(): void
    {
        Storage::fake('documents');

        $this->expectExceptionObject(new InvalidArgumentException('Unknown document category [marketing_brochure].'));

        $this->app->make(DocumentStore::class)->storeContents(self::PDF, 'marketing_brochure', 'brochure.pdf');
    }

    public function test_strips_folders_and_control_characters_from_the_original_name(): void
    {
        Storage::fake('documents');

        $document = $this->app->make(DocumentStore::class)->storeContents(self::PDF, 'hr_policy', "../../etc/vat\x07 certificate.pdf");

        $this->assertSame('vat certificate.pdf', $document->original_name);
    }

    private static function pngBytes(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
    }
}
