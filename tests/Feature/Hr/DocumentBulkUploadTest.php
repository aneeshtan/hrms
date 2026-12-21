<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\DocumentKind;
use App\Hr\DocumentUpload\BulkDocuments;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\EmployeeDocument;
use App\Models\EmployeeProfile;
use App\Models\HrDocumentUpload;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Staff document scans uploaded many at a time, matched by file name, checked and filed on the employee records. */
class DocumentBulkUploadTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    private User $hr;

    private User $person;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-02-02 06:00:00', 'UTC'));
        Storage::fake(config('hr.documents.disk'));

        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR', 'email' => 'hana@example.test']);
        $this->person = User::factory()->role(Role::Employee)->create(['name' => 'Sami Staff', 'email' => 'sami.k@example.test', 'reports_to_id' => null]);
        $this->other = User::factory()->role(Role::Employee)->create(['name' => 'Omar Other', 'email' => 'omar@example.test']);
        EmployeeProfile::factory()->create(['user_id' => $this->person->id, 'employee_no' => 'AE0012']);
        EmployeeProfile::factory()->create(['user_id' => $this->hr->id, 'employee_no' => 'AE0001']);
    }

    private function pdf(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, self::PDF);
    }

    /** @param  list<UploadedFile>  $files */
    private function upload(array $files, ?User $as = null): TestResponse
    {
        return $this->actingAsStaff($as ?? $this->hr)->post(route('hr.document-upload.store'), ['files' => $files]);
    }

    private function staged(string $name): HrDocumentUpload
    {
        return HrDocumentUpload::query()->whereHas('document', fn ($query) => $query->where('original_name', $name))->sole();
    }

    public function test_each_kind_word_and_both_ways_of_naming_the_person_are_read(): void
    {
        $bulk = app(BulkDocuments::class);
        $cases = [
            'AE0012_passport.pdf' => DocumentKind::Passport,
            'ae0012-pp.pdf' => DocumentKind::Passport,
            'AE0012 visa.pdf' => DocumentKind::Visa,
            'AE0012_residence.pdf' => DocumentKind::Visa,
            'AE0012_eid.pdf' => DocumentKind::EmiratesId,
            'AE0012_EmiratesID.pdf' => DocumentKind::EmiratesId,
            'AE0012_emirates_id.pdf' => DocumentKind::EmiratesId,
            'AE0012_labour.pdf' => DocumentKind::LabourCard,
            'AE0012_labor.pdf' => DocumentKind::LabourCard,
            'AE0012-labour-card.pdf' => DocumentKind::LabourCard,
            'AE0012_insurance.pdf' => DocumentKind::MedicalInsurance,
            'AE0012_medical.pdf' => DocumentKind::MedicalInsurance,
            'AE0012_medical_insurance.pdf' => DocumentKind::MedicalInsurance,
            'AE0012_contract.pdf' => DocumentKind::Other,
            'sami.k_passport.pdf' => DocumentKind::Passport,
            'SAMI.K-eid-2027-01-15.jpg' => DocumentKind::EmiratesId,
        ];

        foreach ($cases as $name => $kind) {
            $match = $bulk->match($name);
            $this->assertSame($this->person->id, $match['user_id'], $name);
            $this->assertSame($kind, $match['kind'], $name);
        }

        $this->assertSame('2030-05-31', $bulk->match('AE0012_passport_2030-05-31.pdf')['expires_on']);
        $this->assertSame('2027-01-15', $bulk->match('SAMI.K-eid-2027-01-15.jpg')['expires_on']);
        $this->assertNull($bulk->match('AE0012_passport_2030-02-31.pdf')['expires_on']);
        $this->assertStringContainsString('not a real day', (string) $bulk->match('AE0012_passport_2030-02-31.pdf')['note']);
        $this->assertStringContainsString('"contract" is not one we know', (string) $bulk->match('AE0012_contract.pdf')['note']);
        $this->assertNull($bulk->match('AE0012_passport.pdf')['note']);
    }

    public function test_files_are_staged_privately_and_unmatched_rows_are_highlighted(): void
    {
        $this->upload([
            $this->pdf('AE0012_passport_2030-05-31.pdf'),
            $this->pdf('nobody_visa.pdf'),
        ])->assertRedirect(route('hr.document-upload.index'))->assertSessionHas('hr_status', '2 files are ready to check below.');

        $matched = $this->staged('AE0012_passport_2030-05-31.pdf');
        $this->assertSame($this->person->id, $matched->user_id);
        $this->assertSame('2030-05-31', $matched->expires_on?->toDateString());
        $this->assertNull($matched->document->documentable_id);
        $this->assertSame('employee_document', $matched->document->category);
        Storage::disk(config('hr.documents.disk'))->assertExists($matched->document->path);

        $unmatched = $this->staged('nobody_visa.pdf');
        $this->assertNull($unmatched->user_id);
        $this->assertStringContainsString('No one has the employee number or email name "nobody"', (string) $unmatched->note);

        $this->actingAsStaff($this->hr)->get(route('hr.document-upload.index'))->assertOk()
            ->assertSee('Check and file (2)')
            ->assertSee('AE0012_passport_2030-05-31.pdf')
            ->assertSee('1 row highlighted')
            ->assertSee('employee AE0012, passport expiring 31 May 2030');
        $this->assertSame(0, EmployeeDocument::query()->count());
    }

    public function test_a_file_of_the_wrong_type_is_refused_and_the_rest_are_taken(): void
    {
        $this->upload([
            UploadedFile::fake()->create('AE0012_passport.exe', 20, 'application/x-msdownload'),
            UploadedFile::fake()->createWithContent('AE0012_visa.pdf', 'MZ not really a pdf'),
            $this->pdf('AE0012_eid_2028-01-01.pdf'),
        ])->assertSessionHas('hr_status', '1 file is ready to check below.')
            ->assertSessionHas('hr_refused', fn (array $refused): bool => count($refused) === 2
                && str_starts_with($refused[0], 'AE0012_passport.exe: only PDF')
                && str_starts_with($refused[1], 'AE0012_visa.pdf:'));

        $this->assertSame(1, HrDocumentUpload::query()->count());
        $this->assertSame(1, Document::query()->count());
    }

    public function test_no_more_than_fifty_files_at_a_time(): void
    {
        $files = array_map(fn (int $i): UploadedFile => $this->pdf('AE0012_other_'.$i.'.pdf'), range(1, BulkDocuments::MAX_FILES + 1));

        $this->upload($files)->assertSessionHasErrors(['files' => 'Upload at most 50 files at a time.']);
        $this->assertSame(0, HrDocumentUpload::query()->count());
    }

    public function test_saving_files_complete_rows_as_a_single_upload_would_and_leaves_the_rest(): void
    {
        $this->upload([
            $this->pdf('AE0012_passport_2030-05-31.pdf'),
            $this->pdf('AE0012_visa.pdf'),
            $this->pdf('nobody_other.pdf'),
        ]);
        $passport = $this->staged('AE0012_passport_2030-05-31.pdf');
        $visa = $this->staged('AE0012_visa.pdf');
        $unknown = $this->staged('nobody_other.pdf');

        $this->actingAsStaff($this->hr)->put(route('hr.document-upload.update'), ['rows' => [
            $passport->id => ['user_id' => $this->person->id, 'kind' => 'passport', 'expires_on' => '2030-05-31', 'number' => 'P1234'],
            $visa->id => ['user_id' => $this->person->id, 'kind' => 'visa', 'expires_on' => ''],
            $unknown->id => ['user_id' => '', 'kind' => 'other', 'expires_on' => ''],
        ]])->assertRedirect(route('hr.document-upload.index'))->assertSessionHas('hr_status', '1 filed, 2 left.');

        $document = EmployeeDocument::query()->sole();
        $this->assertSame($this->person->id, $document->user_id);
        $this->assertSame(DocumentKind::Passport, $document->kind);
        $this->assertSame('P1234', $document->number);
        $this->assertSame('2030-05-31', $document->expires_on?->toDateString());
        $this->assertSame($passport->document_id, $document->document_id);
        $this->assertSame($document->id, (int) $document->scan->documentable_id);
        $this->assertNull(HrDocumentUpload::query()->find($passport->id));
        $this->assertSame(['kind' => 'passport', 'scan' => true, 'expires_on' => '2030-05-31'], array_intersect_key(
            AuditLog::query()->where('action', 'employee_document_saved')->sole()->after ?? [],
            ['kind' => 1, 'scan' => 1, 'expires_on' => 1],
        ));

        $this->assertSame('Add the expiry date: a visa / work permit needs one.', $visa->fresh()->note);
        $this->assertSame('Pick the person.', $unknown->fresh()->note);

        // The person sees their own scan; their manager's access is the same as for a single upload; others do not.
        $this->actingAsStaff($this->person)->get(route('documents.view', $document->document_id))->assertOk();
        $this->actingAsStaff($this->other)->get(route('documents.view', $document->document_id))->assertForbidden();
        $this->actingAsStaff($this->person)->get(route('hr.index'))->assertOk()->assertSee('Open scan');
    }

    public function test_hr_cannot_file_a_document_on_their_own_record(): void
    {
        $this->upload([$this->pdf('AE0001_passport_2031-01-01.pdf')]);
        $own = $this->staged('AE0001_passport_2031-01-01.pdf');
        $this->assertSame($this->hr->id, $own->user_id);
        $this->assertStringContainsString('Ask another HR holder', (string) $own->note);

        $this->actingAsStaff($this->hr)->put(route('hr.document-upload.update'), ['rows' => [
            $own->id => ['user_id' => $this->hr->id, 'kind' => 'passport', 'expires_on' => '2031-01-01'],
        ]])->assertSessionHas('hr_status', '0 filed, 1 left.');

        $this->assertSame(0, EmployeeDocument::query()->count());
        $this->assertSame('This is your own record. Ask another HR holder to file it.', $own->fresh()->note);
    }

    public function test_a_row_is_discarded_with_its_file_and_only_by_whoever_uploaded_it(): void
    {
        $secondHr = User::factory()->role(Role::HumanResources)->create();
        $this->upload([$this->pdf('AE0012_passport.pdf')]);
        $upload = $this->staged('AE0012_passport.pdf');
        $path = $upload->document->path;

        $this->actingAsStaff($secondHr)->delete(route('hr.document-upload.destroy', $upload))->assertNotFound();
        $this->actingAsStaff($this->hr)->delete(route('hr.document-upload.destroy', $upload))
            ->assertSessionHas('hr_status', 'The file is discarded.');

        $this->assertSame(0, HrDocumentUpload::query()->count());
        $this->assertSame(0, Document::query()->count());
        Storage::disk(config('hr.documents.disk'))->assertMissing($path);
    }

    public function test_files_left_unfiled_for_two_days_are_deleted_on_the_next_visit(): void
    {
        $this->upload([$this->pdf('AE0012_passport.pdf')]);
        $old = $this->staged('AE0012_passport.pdf');
        $path = $old->document->path;

        $this->travel(1)->days();
        $this->upload([$this->pdf('AE0012_visa.pdf')]);
        $this->actingAsStaff($this->hr)->get(route('hr.document-upload.index'))->assertOk()->assertSee('Check and file (2)');

        $this->travel(1)->days();
        $this->travel(1)->hours();
        $this->actingAsStaff($this->hr)->get(route('hr.document-upload.index'))->assertOk()->assertSee('Check and file (1)');

        $this->assertNull(HrDocumentUpload::query()->find($old->id));
        $this->assertNull(Document::query()->find($old->document_id));
        Storage::disk(config('hr.documents.disk'))->assertMissing($path);
        $this->assertSame(1, HrDocumentUpload::query()->count());
    }

    public function test_only_people_with_manage_hr_reach_the_page(): void
    {
        $this->actingAsStaff($this->person)->get(route('hr.document-upload.index'))->assertForbidden();
        $this->upload([$this->pdf('AE0012_passport.pdf')], $this->person)->assertForbidden();
        $this->actingAsStaff($this->person)->put(route('hr.document-upload.update'), ['rows' => []])->assertForbidden();
        $this->assertSame(0, HrDocumentUpload::query()->count());

        $this->actingAsStaff($this->person)->get(route('hr.index'))->assertOk()->assertDontSee('Upload many documents at once');
        $this->actingAsStaff($this->hr)->get(route('hr.index'))->assertOk()->assertSee('Upload many documents at once');
        $this->actingAsStaff($this->hr)->get(route('hr.document-upload.index'))->assertOk()->assertSee('Nothing waiting');
    }

    public function test_submitting_the_same_rows_twice_files_each_scan_once(): void
    {
        $this->upload([$this->pdf('AE0012_passport_2030-05-31.pdf'), $this->pdf('AE0012_other.pdf')]);
        $rows = [
            $this->staged('AE0012_passport_2030-05-31.pdf')->id => ['user_id' => $this->person->id, 'kind' => 'passport', 'expires_on' => '2030-05-31'],
            $this->staged('AE0012_other.pdf')->id => ['user_id' => $this->person->id, 'kind' => 'other', 'expires_on' => ''],
        ];

        $this->actingAsStaff($this->hr)->put(route('hr.document-upload.update'), ['rows' => $rows])->assertSessionHas('hr_status', '2 filed, 0 left.');
        $this->actingAsStaff($this->hr)->put(route('hr.document-upload.update'), ['rows' => $rows])->assertSessionHas('hr_status', '0 filed, 0 left.');

        $this->assertSame(2, EmployeeDocument::query()->count());
        $this->assertSame(2, AuditLog::query()->where('action', 'employee_document_saved')->count());
        $this->assertSame(0, HrDocumentUpload::query()->count());
    }

    public function test_a_filed_scan_is_never_pruned_and_a_pruned_scan_cannot_be_filed(): void
    {
        $this->upload([$this->pdf('AE0012_passport.pdf'), $this->pdf('AE0012_visa.pdf')]);
        $filed = $this->staged('AE0012_passport.pdf');
        $pruned = $this->staged('AE0012_visa.pdf');

        $this->actingAsStaff($this->hr)->put(route('hr.document-upload.update'), ['rows' => [
            $filed->id => ['user_id' => $this->person->id, 'kind' => 'passport', 'expires_on' => '2030-01-01'],
        ]])->assertSessionHas('hr_status', '1 filed, 1 left.');

        $this->travel(BulkDocuments::KEEP_DAYS + 1)->days();
        $this->artisan('hr:document-uploads:prune')->expectsOutput('1 staged scan deleted.')->assertSuccessful();

        $this->assertNotNull(Document::query()->find($filed->document_id));
        Storage::disk(config('hr.documents.disk'))->assertExists($filed->document->path);
        $this->assertNull(Document::query()->find($pruned->document_id));

        $this->actingAsStaff($this->hr)->put(route('hr.document-upload.update'), ['rows' => [
            $pruned->id => ['user_id' => $this->person->id, 'kind' => 'visa', 'expires_on' => '2030-01-01'],
        ]])->assertSessionHas('hr_status', '0 filed, 0 left.');
        $this->assertSame(1, EmployeeDocument::query()->count());
    }

    public function test_the_nightly_prune_removes_old_scans_of_an_uploader_who_was_deleted(): void
    {
        $leaver = User::factory()->role(Role::HumanResources)->create();
        $this->upload([$this->pdf('AE0012_passport.pdf')], $leaver);
        $upload = $this->staged('AE0012_passport.pdf');
        $path = $upload->document->path;

        $leaver->forceDelete();
        $this->assertNull($upload->fresh()->uploaded_by);

        $this->artisan('hr:document-uploads:prune')->expectsOutput('0 staged scans deleted.');
        $this->travel(BulkDocuments::KEEP_DAYS + 1)->days();
        $this->artisan('hr:document-uploads:prune')->expectsOutput('1 staged scan deleted.');

        $this->assertSame(0, HrDocumentUpload::query()->count());
        $this->assertNull(Document::query()->find($upload->document_id));
        Storage::disk(config('hr.documents.disk'))->assertMissing($path);
    }

    public function test_a_hyphenated_name_is_read_as_one_person_before_it_is_split(): void
    {
        $mary = User::factory()->role(Role::Employee)->create(['email' => 'mary@example.test']);
        $maryJane = User::factory()->role(Role::Employee)->create(['email' => 'mary-jane@example.test']);
        $bulk = app(BulkDocuments::class);

        foreach (['mary-jane.pdf', 'Mary_Jane.pdf', 'mary jane.pdf'] as $name) {
            $match = $bulk->match($name);
            $this->assertSame($maryJane->id, $match['user_id'], $name);
            $this->assertSame(DocumentKind::Other, $match['kind'], $name);
            $this->assertNull($match['note'], $name);
        }

        $this->assertSame(DocumentKind::Passport, $bulk->match('mary-jane_passport.pdf')['kind']);
        $this->assertSame($maryJane->id, $bulk->match('mary-jane_passport.pdf')['user_id']);

        $split = $bulk->match('mary-smith.pdf');
        $this->assertSame($mary->id, $split['user_id']);
        $this->assertSame(DocumentKind::Other, $split['kind']);
        $this->assertStringContainsString('Check the person', (string) $split['note']);
    }
}
