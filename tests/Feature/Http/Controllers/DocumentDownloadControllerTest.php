<?php

namespace Tests\Feature\Http\Controllers;

use App\Auth\Role;
use App\Documents\DocumentStore;
use App\Models\Document;
use App\Models\EmployeeDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DocumentDownloadControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_the_person_downloads_their_own_document_as_a_private_attachment(): void
    {
        Storage::fake('documents');
        $person = User::factory()->role(Role::Employee)->create();
        $document = $this->storePassportOf($person);

        $response = $this->actingAsStaff($person)->get(route('documents.download', $document));

        $response->assertDownload('Sample Passport.pdf');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox");
        $this->assertDatabaseHas('audit_logs', ['action' => 'document_downloaded', 'user_id' => $person->id, 'entity_id' => $document->id]);
    }

    public function test_a_colleague_is_forbidden_and_nothing_is_audited(): void
    {
        Storage::fake('documents');
        $document = $this->storePassportOf(User::factory()->role(Role::Employee)->create());
        $colleague = User::factory()->role(Role::Employee)->create();

        $response = $this->actingAsStaff($colleague)->get(route('documents.download', $document));

        $response->assertForbidden();
        $this->assertDatabaseMissing('audit_logs', ['action' => 'document_downloaded']);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        Storage::fake('documents');
        $document = $this->storePassportOf(User::factory()->role(Role::Employee)->create());

        $response = $this->get(route('documents.download', $document));

        $response->assertRedirectToRoute('login');
    }

    public function test_unknown_document_returns_404(): void
    {
        $administrator = User::factory()->role(Role::Administrator)->create();

        $response = $this->actingAsStaff($administrator)->get(route('documents.download', ['document' => '00000000-0000-0000-0000-000000000000']));

        $response->assertNotFound();
    }

    public function test_private_files_are_not_reachable_through_a_storage_url(): void
    {
        $response = $this->get('/storage/employee_document/2026/09/anything.pdf');

        $response->assertNotFound();
    }

    private function storePassportOf(User $person): Document
    {
        $passport = EmployeeDocument::factory()->create(['user_id' => $person->id]);

        return $this->app->make(DocumentStore::class)->storeContents(
            "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n",
            'employee_document',
            'Sample Passport.pdf',
            $passport,
        );
    }
}
