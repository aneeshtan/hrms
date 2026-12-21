<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\DocumentKind;
use App\Models\EmployeeDocument;
use App\Models\HrDocumentSubmission;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** A person sends in their own staff document; it goes on their file only once HR has checked it. */
class DocumentSubmissionsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $person;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2027-02-02 06:00:00', 'UTC'));
        Storage::fake(config('hr.documents.disk'));
        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->person = User::factory()->role(Role::Employee)->create(['name' => 'Sami Staff']);
        EmployeeDocument::factory()->create(['user_id' => $this->person->id, 'kind' => DocumentKind::Passport, 'number' => 'OLD1', 'expires_on' => '2027-01-10', 'alert_stage' => 'expired']);
    }

    private function pdf(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('passport.pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n");
    }

    public function test_a_sent_copy_waits_for_hr_and_replaces_the_one_on_file_when_approved(): void
    {
        $this->actingAsStaff($this->person)->get(route('hr.index'))->assertOk()->assertSee('Send the renewed one')->assertSee('Send HR a document');

        $this->actingAsStaff($this->person)->post(route('hr.me.documents.store'), ['kind' => 'passport', 'expires_on' => '2032-03-01'])->assertSessionHasErrors('scan');
        $this->actingAsStaff($this->person)->post(route('hr.me.documents.store'), ['kind' => 'passport', 'expires_on' => '2026-03-01', 'scan' => $this->pdf()])->assertSessionHasErrors('expires_on');

        $this->actingAsStaff($this->person)->post(route('hr.me.documents.store'), ['kind' => 'passport', 'number' => 'NEW2', 'expires_on' => '2032-03-01', 'scan' => $this->pdf()])
            ->assertRedirect(route('hr.index').'#documents')->assertSessionHas('hr_status');

        $sent = HrDocumentSubmission::query()->sole();
        $this->assertSame([HrDocumentSubmission::WAITING, $this->person->id], [$sent->status, $sent->user_id]);
        // The record on file has not changed yet.
        $this->assertSame('OLD1', EmployeeDocument::query()->sole()->number);
        $this->assertSame(HrNotice::DOCUMENT_SUBMITTED, $this->hr->unreadNotifications()->sole()->data['kind']);

        // The person and HR open the waiting scan; nobody else does.
        $this->actingAsStaff($this->person)->get(route('documents.view', $sent->document_id))->assertOk();
        $this->actingAsStaff($this->hr)->get(route('documents.view', $sent->document_id))->assertOk();
        $this->actingAsStaff(User::factory()->role(Role::Employee)->create())->get(route('documents.view', $sent->document_id))->assertForbidden();

        $this->actingAsStaff($this->person)->get(route('hr.index'))->assertSee('Waiting for HR to check')->assertSee('New copy with HR');
        $this->actingAsStaff($this->hr)->get(route('hr.index'))->assertSee('Documents to check (1)')->assertSee('Replaces the one on file');

        // Only HR decides; HR corrects the date read from the scan.
        $this->actingAsStaff($this->person)->put(route('hr.document-checks.decide', $sent), ['decision' => 'approve'])->assertForbidden();
        $this->actingAsStaff($this->hr)->put(route('hr.document-checks.decide', $sent), ['decision' => 'approve', 'number' => 'NEW2', 'expires_on' => '2032-03-11'])
            ->assertSessionHas('hr_status', 'Sami Staff\'s passport is filed.');

        $filed = EmployeeDocument::query()->sole();
        $this->assertSame(['NEW2', '2032-03-11', null, $sent->document_id], [$filed->number, $filed->expires_on->toDateString(), $filed->alert_stage, $filed->document_id]);
        $this->assertSame(HrDocumentSubmission::APPROVED, $sent->fresh()->status);
        $this->assertSame('Your passport is on your file', $this->person->unreadNotifications()->sole()->data['title']);
        $this->actingAsStaff($this->person)->get(route('documents.view', $sent->document_id))->assertOk();

        // A copy is checked once.
        $this->actingAsStaff($this->hr)->put(route('hr.document-checks.decide', $sent), ['decision' => 'decline', 'reason' => 'Late'])->assertSessionHas('hr_error');
    }

    public function test_a_declined_copy_tells_the_person_why_and_leaves_the_file_alone(): void
    {
        $sent = HrDocumentSubmission::factory()->create(['user_id' => $this->person->id]);

        $this->actingAsStaff($this->hr)->put(route('hr.document-checks.decide', $sent), ['decision' => 'decline'])->assertSessionHas('hr_error');
        $this->actingAsStaff($this->hr)->put(route('hr.document-checks.decide', $sent), ['decision' => 'decline', 'reason' => 'The photo is cut off.'])->assertSessionHas('hr_status');

        $this->assertSame(HrDocumentSubmission::DECLINED, $sent->fresh()->status);
        $this->assertSame('OLD1', EmployeeDocument::query()->sole()->number);
        $this->assertSame('Your passport was not accepted', $this->person->unreadNotifications()->sole()->data['title']);
        $this->actingAsStaff($this->person)->get(route('hr.index'))->assertSee('Not accepted')->assertSee('The photo is cut off.')->assertSee('Send it again');

        // Sending again clears the declined one from the list.
        $this->actingAsStaff($this->person)->post(route('hr.me.documents.store'), ['kind' => 'passport', 'expires_on' => '2032-03-01', 'scan' => $this->pdf()]);
        $this->actingAsStaff($this->person)->get(route('hr.index'))->assertDontSee('Send it again')->assertSee('Waiting for HR to check');
    }

    public function test_sending_again_replaces_the_waiting_copy_and_only_its_owner_takes_it_back(): void
    {
        $send = fn () => $this->actingAsStaff($this->person)->post(route('hr.me.documents.store'), ['kind' => 'passport', 'expires_on' => '2032-03-01', 'scan' => $this->pdf()]);
        $send();
        $send();
        $sent = HrDocumentSubmission::query()->sole();

        $this->actingAsStaff($this->hr)->delete(route('hr.me.documents.withdraw', $sent))->assertNotFound();
        $this->actingAsStaff($this->person)->delete(route('hr.me.documents.withdraw', $sent))->assertSessionHas('hr_status');
        $this->assertSame(0, HrDocumentSubmission::query()->count());
    }
}
