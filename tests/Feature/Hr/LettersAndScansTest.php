<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\DocumentKind;
use App\Models\Document;
use App\Models\EmployeeDocument;
use App\Models\EmployeeProfile;
use App\Models\HrLetter;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** HR letters with a verification code, and the scan kept with a staff document. */
class LettersAndScansTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $person;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-02-02 06:00:00', 'UTC'));
        Storage::fake(config('hr.documents.disk'));

        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->person = User::factory()->role(Role::Employee)->create(['name' => 'Sami Staff']);
        $this->other = User::factory()->role(Role::Employee)->create(['name' => 'Omar Other']);
        EmployeeProfile::factory()->create(['user_id' => $this->person->id, 'joined_on' => '2025-06-01', 'nationality' => 'Indian']);
        EmployeeDocument::factory()->create(['user_id' => $this->person->id, 'kind' => DocumentKind::Passport, 'number' => 'P7788']);
    }

    public function test_a_person_asks_for_a_letter_hr_fills_the_gaps_and_issues_it_with_a_code(): void
    {
        $this->actingAsStaff($this->person)->post(route('hr.letters.store'), [
            'type' => 'salary_certificate', 'addressed_to' => 'Emirates NBD', 'purpose' => 'opening a bank account',
        ])->assertRedirect(route('hr.index').'#my-letters')->assertSessionHas('hr_status');

        $letter = HrLetter::query()->sole();
        $this->assertSame($this->person->id, $letter->user_id);
        $this->assertSame(HrLetter::REQUESTED, $letter->status);
        $bell = $this->hr->unreadNotifications()->sole();
        $this->assertSame(HrNotice::LETTER_REQUESTED, $bell->data['kind']);
        $this->assertSame('Salary certificate asked for by Sami Staff', $bell->data['title']);

        // HR sees a draft built from the employee file, with the salary left to fill in.
        $this->actingAsStaff($this->hr)->get(route('hr.index'))->assertOk()
            ->assertSee('Letters to issue (1)')
            ->assertSee('Sami Staff, Indian national, holder of passport no. P7788, has been employed with Example Company since 1 June 2025')
            ->assertSee('[currency and amount]')
            ->assertSee('for opening a bank account, without any liability');

        $decide = fn (User $user, array $data) => $this->actingAsStaff($user)->put(route('hr.letters.update', $letter), $data);

        $decide($this->person, ['action' => 'issue', 'body' => 'I am the CEO.'])->assertForbidden();
        $decide($this->hr, ['action' => 'issue', 'body' => 'Salary is [currency and amount].'])
            ->assertSessionHas('hr_error', 'Fill in or remove the parts in [square brackets] before issuing the letter.');
        $decide($this->hr, ['action' => 'decline'])->assertSessionHasErrors('note');
        $this->assertSame(HrLetter::REQUESTED, $letter->fresh()->status);

        $body = "This is to certify that Sami Staff has been employed since 1 June 2025.\n\nTheir total monthly salary is USD 4,000.";
        $decide($this->hr, ['action' => 'issue', 'body' => $body])->assertSessionHas('hr_status');

        $letter->refresh();
        $this->assertSame(HrLetter::ISSUED, $letter->status);
        $this->assertSame('HR-2027-'.str_pad((string) $letter->id, 4, '0', STR_PAD_LEFT), $letter->reference);
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{12}$/', $letter->code);
        $this->assertSame($body, $letter->body);
        $this->assertStringNotContainsString('4,000', (string) DB::table('hr_letters')->value('body'));
        $this->assertSame('Your salary certificate is ready', $this->person->unreadNotifications()->sole()->data['title']);

        // An issued letter is final.
        $decide($this->hr, ['action' => 'decline', 'note' => 'Changed my mind'])->assertSessionHas('hr_error');

        // The person and HR download the PDF; nobody else does.
        $pdf = $this->actingAsStaff($this->person)->get(route('hr.letters.pdf', $letter))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->actingAsStaff($this->hr)->get(route('hr.letters.pdf', $letter))->assertOk();
        $this->actingAsStaff($this->other)->get(route('hr.letters.pdf', $letter))->assertForbidden();

        $html = view('hr.letter', ['letter' => $letter, 'paragraphs' => preg_split('/\R{2,}/', $body), 'address' => 'Dubai'])->render();
        $this->assertStringContainsString('Salary Certificate', $html);
        $this->assertStringContainsString('To: Emirates NBD', $html);
        $this->assertStringContainsString('USD 4,000', $html);
        $this->assertStringContainsString('Verification code '.implode('-', str_split($letter->code, 4)), $html);
        $this->assertStringContainsString('Hana HR', $html);

        // HR confirms a code however it is typed; a wrong code is not genuine.
        $this->actingAsStaff($this->other)->post(route('hr.letters.verify'), ['code' => $letter->code])->assertForbidden();
        $this->actingAsStaff($this->hr)->post(route('hr.letters.verify'), ['code' => strtolower(implode('-', str_split($letter->code, 4)))])
            ->assertSessionHas('hr_verified', fn (array $result): bool => $result['genuine'] && str_contains($result['text'], $letter->reference.' for Sami Staff'));
        $this->actingAsStaff($this->hr)->post(route('hr.letters.verify'), ['code' => 'NOTAREALCODE'])
            ->assertSessionHas('hr_verified', fn (array $result): bool => ! $result['genuine']);

        $this->actingAsStaff($this->person)->get(route('hr.index'))->assertSee('Download PDF')->assertSee($letter->reference)->assertDontSee('Letters to issue');
    }

    public function test_hr_raises_and_declines_letters_but_never_decides_their_own(): void
    {
        $this->actingAsStaff($this->other)->post(route('hr.letters.store'), ['type' => 'noc', 'member' => $this->person->id])->assertForbidden();

        $this->actingAsStaff($this->hr)->post(route('hr.letters.store'), ['type' => 'experience', 'member' => $this->person->id])
            ->assertRedirect(route('hr.index').'#letters');
        $raised = HrLetter::query()->sole();
        $this->assertSame($this->person->id, $raised->user_id);
        $this->assertSame($this->hr->id, $raised->created_by);
        $this->actingAsStaff($this->hr)->get(route('hr.index'))->assertSee('[last working day]');

        $this->actingAsStaff($this->hr)->put(route('hr.letters.update', $raised), ['action' => 'decline', 'note' => 'Still employed'])->assertSessionHas('hr_status');
        $this->assertSame(HrLetter::DECLINED, $raised->fresh()->status);
        $this->assertSame('Still employed', $this->person->unreadNotifications()->sole()->data['body']);
        $this->actingAsStaff($this->person)->get(route('hr.letters.pdf', $raised))->assertForbidden();

        // HR's own letter waits for someone else.
        $this->actingAsStaff($this->hr)->post(route('hr.letters.store'), ['type' => 'employment']);
        $own = HrLetter::query()->where('user_id', $this->hr->id)->sole();
        $this->actingAsStaff($this->hr)->put(route('hr.letters.update', $own), ['action' => 'issue', 'body' => 'Hana works here.'])
            ->assertSessionHas('hr_error', 'Someone else in HR, or an administrator, issues your own letter.');

        $admin = User::factory()->role(Role::Administrator)->create(['name' => 'Adel Admin']);
        $this->actingAsStaff($admin)->put(route('hr.letters.update', $own), ['action' => 'issue', 'body' => 'Hana works here.'])->assertSessionHas('hr_status');
        $this->assertTrue($own->fresh()->isIssued());
    }

    public function test_hr_keeps_a_scan_with_a_document_and_only_hr_and_its_owner_open_it(): void
    {
        $upload = fn (User $user, array $data) => $this->actingAsStaff($user)->post(route('hr.documents.store', $this->person), $data);
        $pdf = UploadedFile::fake()->createWithContent('visa.pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n");

        $upload($this->person, ['kind' => 'visa', 'scan' => $pdf])->assertForbidden();
        $upload($this->hr, ['kind' => 'visa', 'scan' => UploadedFile::fake()->create('visa.exe', 20, 'application/x-msdownload')])->assertSessionHasErrors('scan');
        $this->assertSame(0, Document::query()->count());

        $upload($this->hr, ['kind' => 'visa', 'number' => 'V1', 'expires_on' => '2028-01-01', 'scan' => $pdf])->assertSessionHas('hr_status');

        $visa = EmployeeDocument::query()->where('kind', 'visa')->sole();
        $scan = Document::query()->sole();
        $this->assertSame($scan->id, $visa->document_id);
        $this->assertSame('employee_document', $scan->category);
        $this->assertSame('application/pdf', $scan->mime_type);
        $this->assertTrue($scan->documentable->is($visa));

        $this->actingAsStaff($this->hr)->get(route('documents.download', $scan))->assertOk();
        $this->actingAsStaff($this->person)->get(route('documents.view', $scan))->assertOk();
        $this->actingAsStaff($this->other)->get(route('documents.download', $scan))->assertForbidden();

        $this->actingAsStaff($this->person)->get(route('hr.index'))->assertSee('Open scan');
        $this->actingAsStaff($this->hr)->get(route('hr.index', ['person' => $this->person->id]))->assertSee(route('documents.view', $scan), false)->assertSee('No scan');

        // Correcting the date without a new file keeps the scan.
        $upload($this->hr, ['kind' => 'visa', 'number' => 'V1', 'expires_on' => '2028-02-01']);
        $this->assertSame($scan->id, $visa->fresh()->document_id);
    }
}
