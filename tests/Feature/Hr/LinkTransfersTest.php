<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\LeaveDenied;
use App\Hr\Links\LinkTransfers;
use App\Models\AuditLog;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrCompany;
use App\Models\HrLink;
use App\Models\HrLinkOutbox;
use App\Models\HrLinkTransfer;
use App\Models\HrSeparation;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Feature\Hr\Concerns\LinksTwoInstalls;
use Tests\TestCase;

/**
 * Moving a person from a subsidiary to its head office: started by HR, approved by a second person, accepted or declined
 * by the head office's group HR. Accepting creates the account without a password and tells the sender, which records
 * the leaving through its exit records. Because both installs share one test database, the sender's copy of the person
 * gets another email once the offer is sent, as it would be a different database in real life.
 */
class LinkTransfersTest extends TestCase
{
    use LazilyRefreshDatabase;
    use LinksTwoInstalls;

    private HrLink $hoLink;

    private HrLink $subLink;

    private User $person;

    private User $starter;

    private User $approver;

    private HrCompany $hoCompany;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTwoInstalls();
        [$this->hoLink, $this->subLink] = $this->pair();

        $company = HrCompany::factory()->create(['name' => 'SAMPLE Sub Trading']);
        $this->hoCompany = HrCompany::factory()->create(['name' => 'SAMPLE Head Trading']);
        $this->person = User::factory()->role(Role::Employee)->create(['name' => 'SAMPLE Dana', 'email' => 'dana@example.com']);
        EmployeeProfile::factory()->create(['user_id' => $this->person->id, 'company_id' => $company->id, 'joined_on' => '2023-05-01', 'designation' => 'Analyst', 'employee_no' => 'SUB-7']);
        EmployeePay::factory()->create(['user_id' => $this->person->id]);
        $this->starter = User::factory()->role(Role::HumanResources)->create(['name' => 'Sub HR One']);
        $this->approver = User::factory()->role(Role::HumanResources)->create(['name' => 'Sub HR Two']);
    }

    public function test_a_transfer_is_started_approved_sent_and_accepted(): void
    {
        $transfer = $this->startAndApprove();

        $incoming = HrLinkTransfer::query()->where('direction', HrLinkTransfer::INCOMING)->sole();
        $this->assertSame(HrLinkTransfer::WAITING, $incoming->status);
        $this->assertSame('SAMPLE Dana', $incoming->person_name);
        $this->assertSame('SAMPLE Subsidiary', $incoming->origin_name);
        $this->assertFalse($incoming->pay_included);
        $this->assertNull(((array) $incoming->payload)['pay'] ?? null);
        $this->assertSame(HrLinkTransfer::SENT, $transfer->fresh()->status);

        $page = $this->as('ho', fn () => $this->actingAsStaff($this->hoAdmin)->get(route('hr.links.transfers.show', $incoming)));
        $page->assertOk()->assertSee('SAMPLE Dana')->assertSee('Accept and create the account');

        $accepted = $this->as('ho', fn () => $this->actingAsStaff($this->hoAdmin)->post(route('hr.links.transfers.accept', $incoming), ['company_id' => $this->hoCompany->id]));
        $accepted->assertOk()->assertSee('one-time setup link');
        $this->assertStringContainsString('no-store', (string) $accepted->headers->get('Cache-Control'));

        $created = User::query()->where('email', 'dana@example.com')->sole();
        $this->assertNotSame($this->person->id, $created->id);
        $this->assertSame(Role::Employee, $created->role);
        $this->assertNull($created->getRawOriginal('password'));
        $this->assertSame($this->hoCompany->id, $created->employeeProfile->company_id);
        $this->assertSame('2023-05-01', $created->employeeProfile->joined_on->toDateString());
        $this->assertSame('SUB-7', $created->employeeProfile->previous_employee_no);
        $this->assertSame(0, EmployeePay::query()->where('user_id', $created->id)->count(), 'Pay was not agreed on this link.');
        $this->assertSame(HrLinkTransfer::ACCEPTED, $incoming->fresh()->status);

        $this->deliverOutbox();

        $this->assertSame(HrLinkTransfer::COMPLETED, $transfer->fresh()->status);
        $separation = HrSeparation::query()->where('user_id', $this->person->id)->sole();
        $this->assertSame(HrSeparation::TRANSFER, $separation->kind);
        $this->assertStringContainsString('Transferred to SAMPLE Head Office', (string) $this->person->fresh()->employeeProfile->exit_reason);
        $this->assertTrue(AuditLog::query()->where('action', 'hr_link_transfer_accepted')->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'hr_link_transfer_approved')->exists());
    }

    public function test_the_person_who_started_a_transfer_cannot_approve_it(): void
    {
        $transfer = app(LinkTransfers::class)->start($this->person, (string) $this->subLink->id, now()->addWeek()->toDateString(), $this->starter);

        $this->expectException(LeaveDenied::class);
        app(LinkTransfers::class)->approve($transfer, $this->starter);
    }

    public function test_nothing_is_sent_before_the_second_person_approves(): void
    {
        $this->as('sub', fn () => $this->actingAsStaff($this->starter)->post(route('hr.links.transfers.store'), [
            'person_id' => $this->person->id, 'destination' => (string) $this->subLink->id, 'effective_on' => now()->addWeek()->toDateString(),
        ]))->assertRedirect(route('hr.links.transfers.index'));

        $this->actingAsStaff($this->starter)->get(route('hr.links.transfers.index'))->assertOk()->assertSee('SAMPLE Dana')->assertDontSee('Approve and send');
        $this->actingAsStaff($this->approver)->get(route('hr.links.transfers.index'))->assertOk()->assertSee('Approve and send');

        $this->assertSame(0, HrLinkOutbox::query()->count());
        $this->assertSame(0, HrLinkTransfer::query()->where('direction', HrLinkTransfer::INCOMING)->count());
    }

    public function test_pay_goes_with_the_person_only_where_both_sides_agreed(): void
    {
        $this->subLink->forceFill(['share_pay' => true, 'accept_pay' => true])->save();
        $this->hoLink->forceFill(['share_pay' => true, 'accept_pay' => true])->save();

        $this->startAndApprove();
        $incoming = HrLinkTransfer::query()->where('direction', HrLinkTransfer::INCOMING)->sole();
        $this->assertTrue($incoming->pay_included);

        $this->as('ho', fn () => app(LinkTransfers::class)->accept($incoming, ['company_id' => $this->hoCompany->id], $this->hoAdmin));

        $created = User::query()->where('email', 'dana@example.com')->sole();
        $this->assertSame('3000.00', (string) EmployeePay::query()->where('user_id', $created->id)->sole()->basic);
    }

    public function test_a_declined_transfer_tells_the_sender_and_keeps_nothing(): void
    {
        $transfer = $this->startAndApprove();
        $incoming = HrLinkTransfer::query()->where('direction', HrLinkTransfer::INCOMING)->sole();

        $this->as('ho', fn () => $this->actingAsStaff($this->hoAdmin)->post(route('hr.links.transfers.decline', $incoming), ['reason' => 'No open position']))->assertRedirect();
        $this->deliverOutbox();

        $this->assertNull($incoming->fresh()->payload);
        $this->assertSame(HrLinkTransfer::DECLINED, $transfer->fresh()->status);
        $this->assertSame('No open position', $transfer->fresh()->decline_reason);
        $this->assertSame(0, HrSeparation::query()->count());
        $this->assertSame(0, User::query()->where('email', 'dana@example.com')->count());
    }

    public function test_accepting_again_or_receiving_the_offer_again_creates_nothing_more(): void
    {
        $this->startAndApprove();
        $incoming = HrLinkTransfer::query()->where('direction', HrLinkTransfer::INCOMING)->sole();
        $transfers = app(LinkTransfers::class);

        $this->assertNotNull($this->as('ho', fn () => $transfers->accept($incoming, ['company_id' => $this->hoCompany->id], $this->hoAdmin)));
        $this->assertNull($this->as('ho', fn () => $transfers->accept($incoming, ['company_id' => $this->hoCompany->id], $this->hoAdmin)));

        $offer = HrLinkOutbox::query()->where('link_id', $this->subLink->id)->sole();
        $offer->forceFill(['status' => HrLinkOutbox::PENDING])->save();
        $this->deliverOutbox();

        $this->assertSame(1, User::query()->where('email', 'dana@example.com')->count());
        $this->assertSame(1, HrLinkTransfer::query()->where('direction', HrLinkTransfer::INCOMING)->count());
        $this->assertSame(1, HrSeparation::query()->count());
    }

    public function test_an_email_already_in_use_is_refused_not_merged(): void
    {
        $this->startAndApprove();
        $incoming = HrLinkTransfer::query()->where('direction', HrLinkTransfer::INCOMING)->sole();
        $existing = User::factory()->create(['email' => 'DANA@example.com']);

        try {
            $this->as('ho', fn () => app(LinkTransfers::class)->accept($incoming, ['company_id' => $this->hoCompany->id], $this->hoAdmin));
            $this->fail('A duplicate email was accepted.');
        } catch (LeaveDenied $refused) {
            $this->assertStringContainsString('nothing was merged', $refused->getMessage());
        }

        $this->assertSame(HrLinkTransfer::WAITING, $incoming->fresh()->status);
        $this->assertSame(1, User::query()->whereRaw('lower(email) = ?', ['dana@example.com'])->count());
        $this->assertSame($existing->id, User::query()->whereRaw('lower(email) = ?', ['dana@example.com'])->value('id'));
        $this->assertSame(0, HrLinkOutbox::query()->where('link_id', $this->hoLink->id)->count(), 'The sender is not told anything was accepted.');
    }

    public function test_company_hr_and_employees_cannot_accept_or_see_incoming_transfers(): void
    {
        $this->startAndApprove();
        $incoming = HrLinkTransfer::query()->where('direction', HrLinkTransfer::INCOMING)->sole();
        $companyHr = User::factory()->role(Role::HumanResources)->create();
        HrAccessGrant::factory()->holder($companyHr)->company($this->hoCompany)->create();

        $this->actingAsStaff($companyHr)->get(route('hr.links.transfers.show', $incoming))->assertNotFound();
        $this->actingAsStaff($companyHr)->post(route('hr.links.transfers.accept', $incoming), ['company_id' => $this->hoCompany->id])->assertForbidden();
        $this->actingAsStaff($companyHr)->get(route('hr.links.transfers.index'))->assertOk()->assertDontSee('Coming in');
        $this->actingAsStaff($this->person)->get(route('hr.links.transfers.index'))->assertForbidden();
        $this->assertSame(0, User::query()->where('email', 'dana@example.com')->count());
    }

    private function startAndApprove(): HrLinkTransfer
    {
        $transfers = app(LinkTransfers::class);
        $transfer = $this->as('sub', fn () => $transfers->start($this->person, (string) $this->subLink->id, now()->addWeek()->toDateString(), $this->starter));
        $this->as('sub', fn () => $transfers->approve($transfer, $this->approver));
        $this->person->forceFill(['email' => 'dana.at.subsidiary@example.com'])->save();
        $this->deliverOutbox();

        return $transfer;
    }
}
