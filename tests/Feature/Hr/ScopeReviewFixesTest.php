<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Branding\Branding;
use App\Hr\Access\HrScopes;
use App\Hr\Engage\Surveys;
use App\Hr\Hiring\Onboarding;
use App\Hr\HrAccess;
use App\Hr\LeaveDenied;
use App\Hr\LeaveDesk;
use App\Hr\LeaveImport\PastLeave;
use App\Hr\Letters;
use App\Hr\LetterType;
use App\Hr\Movements\Movements;
use App\Hr\Travel\ExpenseClaims;
use App\Models\Document;
use App\Models\EmployeeBenefit;
use App\Models\EmployeeChangeRequest;
use App\Models\EmployeeMovement;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrApplication;
use App\Models\HrAttendanceDay;
use App\Models\HrBenefit;
use App\Models\HrCandidate;
use App\Models\HrCompany;
use App\Models\HrCostCentre;
use App\Models\HrDocumentSubmission;
use App\Models\HrExpenseClaim;
use App\Models\HrExpenseLine;
use App\Models\HrLetter;
use App\Models\HrOffer;
use App\Models\HrRequisition;
use App\Models\HrSurvey;
use App\Models\HrSurveyInvitation;
use App\Models\HrSurveyQuestion;
use App\Models\HrSurveyResponse;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Notifications\HrNotice;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * The holes an independent review found in scoped HR access, each closed: HR for one company cannot make a whole-group
 * HR account or take over an account they do not look after, pay stays behind the pay grant everywhere it is shown,
 * viewers do not open private papers, and group-wide data stays with group HR.
 */
class ScopeReviewFixesTest extends TestCase
{
    use LazilyRefreshDatabase;

    private HrCompany $gulf;

    private HrCompany $oman;

    private User $groupHr;

    private User $gulfHr;

    private User $gulfPayHr;

    private User $omanHr;

    private User $viewer;

    private User $inGulf;

    private User $inOman;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE']);
        $this->oman = HrCompany::factory()->create(['name' => 'SAMPLE Oman', 'country' => 'OM']);

        $this->groupHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Gina Group']);
        $this->gulfHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Nadia Nopay']);
        HrAccessGrant::factory()->holder($this->gulfHr)->company($this->gulf)->create();
        $this->gulfPayHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Paula Pay']);
        HrAccessGrant::factory()->holder($this->gulfPayHr)->company($this->gulf)->seesPay()->create();
        $this->omanHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Omar Oman']);
        HrAccessGrant::factory()->holder($this->omanHr)->company($this->oman)->seesPay()->create();
        $this->viewer = User::factory()->role(Role::Manager)->create(['name' => 'Vera Viewer']);
        HrAccessGrant::factory()->holder($this->viewer)->country('AE')->viewer()->create();

        $this->inGulf = $this->staffIn($this->gulf, 'Gail Gulf');
        $this->inOman = $this->staffIn($this->oman, 'Ola Oman');
    }

    private function staffIn(HrCompany $company, string $name, array $profile = []): User
    {
        $user = User::factory()->role(Role::Employee)->create(['name' => $name]);
        EmployeeProfile::query()->create(['user_id' => $user->id, 'company_id' => $company->id, ...$profile]);

        return $user;
    }

    /** An application in the Gulf company with an offer in the given status, prepared by HR with pay. */
    private function gulfApplication(string $email, string $offerStatus = HrOffer::ACCEPTED, ?string $letter = null): HrApplication
    {
        $requester = User::factory()->role(Role::Employee)->create();
        $job = HrRequisition::factory()->approved()->create(['company_id' => $this->gulf->id, 'requested_by' => $requester->id, 'headcount' => 1]);
        $candidate = HrCandidate::factory()->create(['email' => $email, 'name' => 'Cara Candidate']);
        $application = HrApplication::factory()->create(['candidate_id' => $candidate->id, 'requisition_id' => $job->id, 'stage' => 'offer']);
        HrOffer::query()->forceCreate([
            'application_id' => $application->id, 'company_id' => $this->gulf->id, 'designation' => 'Clerk', 'start_on' => now()->addMonth()->toDateString(),
            'probation_months' => 0, 'notice_months' => 1, 'currency' => 'USD', 'basic' => 7654.32, 'housing' => 0, 'transport' => 0, 'other' => 0,
            'status' => $offerStatus, 'prepared_by' => $this->gulfPayHr->id, 'range_check' => 'inside', 'letter_body' => $letter,
        ]);

        return $application;
    }

    private function forget(): void
    {
        app(HrScopes::class)->forget();
    }

    // 1. Onboarding cannot hand out a role that does HR work unless HR for the whole group does it.

    public function test_company_hr_cannot_onboard_a_new_account_with_a_role_that_does_hr_work(): void
    {
        $application = $this->gulfApplication('alias@example.test');

        $this->assertNotContains(Role::HumanResources, app(Onboarding::class)->assignableRoles($this->gulfPayHr));
        $this->assertContains(Role::HumanResources, app(Onboarding::class)->assignableRoles($this->groupHr));

        $this->actingAsStaff($this->gulfPayHr)->post(route('hr.hiring.applications.onboard', $application), ['role' => Role::HumanResources->value])
            ->assertRedirect()->assertSessionHas('hr_error');
        $this->assertNull(User::query()->where('email', 'alias@example.test')->first());

        $this->actingAsStaff($this->gulfPayHr)->post(route('hr.hiring.applications.onboard', $application), ['role' => Role::Employee->value])
            ->assertSessionHas('hr_status');
        $this->assertSame(Role::Employee, User::query()->where('email', 'alias@example.test')->sole()->role);
    }

    public function test_group_hr_still_onboards_an_hr_account(): void
    {
        $application = $this->gulfApplication('newhr@example.test');

        $this->actingAsStaff($this->groupHr)->post(route('hr.hiring.applications.onboard', $application), ['role' => Role::HumanResources->value])
            ->assertSessionHas('hr_status');
        $this->assertSame(Role::HumanResources, User::query()->where('email', 'newhr@example.test')->sole()->role);
    }

    // 3. An existing account is taken over only by HR who looks after it, and an administrator's only by an administrator.

    public function test_company_hr_cannot_take_over_an_existing_account_they_do_not_look_after(): void
    {
        $application = $this->gulfApplication('boss@example.test');
        $boss = User::factory()->role(Role::Employee)->create(['email' => 'boss@example.test', 'name' => 'Long Standing']);

        $this->actingAsStaff($this->gulfPayHr)->get(route('hr.hiring.applications.show', $application))
            ->assertOk()->assertDontSee('Long Standing')->assertSee(Onboarding::EXISTING_ACCOUNT_ELSEWHERE);

        $this->actingAsStaff($this->gulfPayHr)->post(route('hr.hiring.applications.onboard', $application), ['confirm_account' => $boss->id])
            ->assertSessionHas('hr_error', Onboarding::EXISTING_ACCOUNT_ELSEWHERE);

        $this->forget();
        $this->assertNull($boss->fresh()->employeeProfile?->company_id);
        $this->assertNull($application->fresh()->hired_user_id);
        $this->assertFalse(app(HrAccess::class)->managesPerson($this->gulfPayHr, $boss));
    }

    public function test_company_hr_hires_someone_employed_in_another_company_and_their_own_hr_approves_the_move(): void
    {
        $mover = $this->staffIn($this->oman, 'Mona Mover', ['joined_on' => now()->subYear()->toDateString()]);
        $application = $this->gulfApplication($mover->email);

        $this->actingAsStaff($this->gulfPayHr)->get(route('hr.hiring.applications.show', $application))
            ->assertOk()->assertSee('Mona Mover')->assertSee('works in another part of the group');

        $this->actingAsStaff($this->gulfPayHr)->post(route('hr.hiring.applications.onboard', $application), ['confirm_account' => $mover->id])
            ->assertSessionHas('hr_status');

        $this->forget();
        $this->assertSame($this->oman->id, $mover->fresh()->employeeProfile->company_id);
        $this->assertSame($mover->id, $application->fresh()->hired_user_id);

        $movement = EmployeeMovement::query()->where('user_id', $mover->id)->sole();
        $movements = app(Movements::class);
        $this->assertFalse($movements->canApprove($this->gulfPayHr, $movement));
        $this->assertFalse($movements->canApprove($this->gulfHr, $movement));
        $this->assertTrue($movements->canApprove($this->omanHr, $movement));
        $this->assertTrue($movements->canApprove($this->groupHr, $movement));
    }

    public function test_an_administrator_account_is_never_taken_over_by_hr_who_is_not_an_administrator(): void
    {
        $application = $this->gulfApplication('admin@example.test');
        $admin = User::factory()->role(Role::Administrator)->create(['email' => 'admin@example.test']);

        $this->actingAsStaff($this->groupHr)->post(route('hr.hiring.applications.onboard', $application), ['confirm_account' => $admin->id])
            ->assertSessionHas('hr_error', 'This email belongs to an administrator\'s account. Only an administrator onboards it.');
        $this->assertNull($admin->fresh()->employeeProfile);
    }

    // 4. Pay and bank change requests stay hidden from HR without pay.

    public function test_pending_pay_and_bank_requests_are_hidden_from_hr_without_pay(): void
    {
        EmployeeChangeRequest::query()->create(['user_id' => $this->inGulf->id, 'kind' => 'pay', 'proposal' => json_encode(['effective_on' => '2027-01-01', 'currency' => 'USD', 'basic' => '98765.43', 'reason' => 'x']), 'status' => EmployeeChangeRequest::PENDING]);
        EmployeeChangeRequest::query()->create(['user_id' => $this->inGulf->id, 'kind' => 'bank', 'proposal' => json_encode(['bank_name' => 'SAMPLE Bank', 'bank_account' => 'AE070331234567890123456']), 'status' => EmployeeChangeRequest::PENDING]);

        $this->actingAsStaff($this->gulfHr)->get(route('hr.movements.index'))
            ->assertOk()
            ->assertDontSee('98,765.43')
            ->assertDontSee('AE070331234567890123456')
            ->assertSee('Your HR access does not include pay.')
            ->assertDontSee('Approve and update the file');

        $this->actingAsStaff($this->gulfPayHr)->get(route('hr.movements.index'))
            ->assertOk()->assertSee('98,765.43')->assertSee('AE070331234567890123456');
    }

    public function test_country_hr_opens_the_movements_page_with_requests_from_several_people(): void
    {
        $countryHr = User::factory()->role(Role::HumanResources)->create();
        HrAccessGrant::factory()->holder($countryHr)->country('AE')->create();
        $second = $this->staffIn($this->gulf, 'Gert Gulf');

        foreach ([$this->inGulf, $second, $this->inOman] as $person) {
            EmployeeChangeRequest::query()->create(['user_id' => $person->id, 'kind' => 'bank', 'proposal' => json_encode(['bank_name' => 'SAMPLE Bank '.$person->id]), 'status' => EmployeeChangeRequest::PENDING]);
        }

        $this->actingAsStaff($countryHr)->get(route('hr.movements.index'))
            ->assertOk()->assertSee('Gail Gulf')->assertSee('Gert Gulf')->assertDontSee('SAMPLE Bank '.$this->inOman->id);
        $this->actingAsStaff($this->groupHr)->get(route('hr.index'))->assertOk();
    }

    // 5. Benefit amounts on the staff file follow the pay rule.

    public function test_benefit_amounts_on_the_staff_file_need_pay(): void
    {
        $benefit = HrBenefit::query()->create(['name' => 'Car allowance', 'currency' => 'USD', 'frequency' => array_key_first(HrBenefit::FREQUENCIES), 'is_active' => true]);
        EmployeeBenefit::query()->create(['user_id' => $this->inGulf->id, 'benefit_id' => $benefit->id, 'amount' => '4321.00', 'currency' => 'USD', 'starts_on' => '2026-01-01', 'created_by' => $this->groupHr->id]);

        $this->actingAsStaff($this->gulfHr)->get(route('hr.people.file', $this->inGulf))
            ->assertOk()->assertSee('Car allowance')->assertDontSee('4,321.00');
        $this->actingAsStaff($this->gulfPayHr)->get(route('hr.people.file', $this->inGulf))
            ->assertOk()->assertSee('4,321.00');
        $this->actingAsStaff($this->inGulf)->get(route('hr.people.file', $this->inGulf))
            ->assertOk()->assertSee('4,321.00');
    }

    // 6. A salary certificate is handled only by HR who sees the person's pay.

    public function test_a_salary_certificate_needs_pay_to_issue_download_and_be_told_about(): void
    {
        $letter = HrLetter::factory()->create(['user_id' => $this->inGulf->id, 'type' => LetterType::SalaryCertificate]);
        $body = 'Their total monthly salary is USD 5,000.';

        $this->actingAsStaff($this->gulfHr)->put(route('hr.letters.update', $letter), ['action' => 'issue', 'body' => $body])->assertSessionHas('hr_error');
        $this->assertSame(HrLetter::REQUESTED, $letter->fresh()->status);

        $this->actingAsStaff($this->gulfPayHr)->put(route('hr.letters.update', $letter), ['action' => 'issue', 'body' => $body])->assertSessionHas('hr_status');
        $this->assertTrue($letter->fresh()->isIssued());

        $this->actingAsStaff($this->gulfHr)->get(route('hr.letters.pdf', $letter))->assertForbidden();
        $this->assertTrue(app(Letters::class)->canDownload($this->inGulf, $letter->fresh()));
        $this->assertTrue(app(Letters::class)->canDownload($this->gulfPayHr, $letter->fresh()));

        $employment = HrLetter::factory()->create(['user_id' => $this->inGulf->id, 'type' => LetterType::Employment]);
        $this->actingAsStaff($this->gulfHr)->put(route('hr.letters.update', $employment), ['action' => 'issue', 'body' => 'Employed here.'])->assertSessionHas('hr_status');

        Notification::fake();
        app(Letters::class)->request($this->inGulf, ['type' => LetterType::SalaryCertificate->value], $this->inGulf);
        Notification::assertSentTo($this->gulfPayHr, HrNotice::class);
        Notification::assertNotSentTo($this->gulfHr, HrNotice::class);
    }

    // 7. Offer amounts, the letter and the joining pay need pay access to the offer's company.

    public function test_hr_without_pay_runs_the_pipeline_but_not_the_offer_amounts(): void
    {
        $application = $this->gulfApplication('offer@example.test', HrOffer::DRAFT);
        $offer = $application->offers()->sole();

        $this->actingAsStaff($this->gulfHr)->get(route('hr.hiring.applications.show', $application))
            ->assertOk()->assertDontSee('7,654.32')->assertSee('Offer amounts are kept by HR whose access includes pay.')->assertDontSee('Approve the offer');
        $this->actingAsStaff($this->gulfPayHr)->get(route('hr.hiring.applications.show', $application))
            ->assertOk()->assertSee('7,654.32');

        $this->actingAsStaff($this->gulfHr)->put(route('hr.hiring.offers.update', $offer), ['action' => 'approve'])->assertSessionHas('hr_error');
        $this->assertSame(HrOffer::DRAFT, $offer->fresh()->status);

        $offer->update(['status' => HrOffer::WITHDRAWN]);
        $this->actingAsStaff($this->gulfHr)->post(route('hr.hiring.offers.store', $application), [
            'designation' => 'Clerk', 'start_on' => now()->addMonth()->toDateString(), 'probation_months' => 3, 'basic' => 5000,
        ])->assertSessionHas('hr_error');
        $this->assertSame(1, $application->offers()->count());

        $offer->update(['status' => HrOffer::SENT, 'letter_body' => 'Dear Cara, your pay is USD 7,654.32.']);
        $this->actingAsStaff($this->gulfHr)->get(route('hr.hiring.offers.download', $offer))->assertForbidden();

        $offer->update(['status' => HrOffer::ACCEPTED]);
        $this->actingAsStaff($this->gulfHr)->post(route('hr.hiring.applications.onboard', $application), ['role' => Role::Employee->value])
            ->assertSessionHas('hr_error');
        $this->assertNull(User::query()->where('email', 'offer@example.test')->first());
    }

    // 8. Viewers read the employee file, not medical certificates or receipts.

    public function test_a_viewer_does_not_open_leave_attachments_or_expense_receipts(): void
    {
        $manager = User::factory()->role(Role::Employee)->create();
        $this->inGulf->forceFill(['reports_to_id' => $manager->id])->save();
        $leave = LeaveRequest::factory()->create(['user_id' => $this->inGulf->id]);
        $certificate = $this->document('leave_attachment', $leave);
        $claim = HrExpenseClaim::factory()->create(['user_id' => $this->inGulf->id]);
        $line = HrExpenseLine::factory()->create(['hr_expense_claim_id' => $claim->id]);
        $receipt = $this->document('hr_expense_receipt', $line);

        foreach ([$certificate, $receipt] as $document) {
            $this->assertTrue(Gate::forUser($this->inGulf)->allows('view-document', $document));
            $this->assertTrue(Gate::forUser($manager)->allows('view-document', $document));
            $this->assertTrue(Gate::forUser($this->gulfHr)->allows('view-document', $document));
            $this->assertFalse(Gate::forUser($this->viewer)->allows('view-document', $document));
        }

        $this->assertFalse(app(ExpenseClaims::class)->canView($this->viewer, $claim));
        $this->assertTrue(app(HrAccess::class)->canRead($this->viewer, $this->inGulf), 'The viewer keeps the employee file.');
        $this->assertFalse(app(HrAccess::class)->canReadPrivate($this->viewer, $this->inGulf));
    }

    private function document(string $category, LeaveRequest|HrExpenseLine $owner): Document
    {
        $document = (new Document)->forceFill([
            'documentable_type' => $owner->getMorphClass(),
            'documentable_id' => $owner->id,
            'category' => $category,
            'disk' => 'local',
            'path' => 'hr/'.$category.'-'.$owner->id,
            'original_name' => 'scan.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 4,
            'sha256' => hash('sha256', $category.$owner->id),
        ]);
        $document->save();

        return $document;
    }

    // 2. Automatic surveys are group HR's, follow their audience, and named answers stay inside the scope.

    public function test_only_group_hr_makes_an_onboarding_or_exit_survey(): void
    {
        $questions = ['questions' => [['label' => 'Why are you leaving?', 'type' => HrSurveyQuestion::TEXT]]];

        $this->actingAsStaff($this->gulfHr)->post(route('hr.surveys.store'), ['title' => 'Gulf exit', 'kind' => HrSurvey::EXIT, 'company_id' => $this->gulf->id, ...$questions])
            ->assertSessionHas('hr_error');
        $this->actingAsStaff($this->gulfHr)->post(route('hr.surveys.store'), ['title' => 'Gulf joiners', 'kind' => HrSurvey::JOINER, 'send_day' => 30, 'company_id' => $this->gulf->id, ...$questions])
            ->assertSessionHas('hr_error');
        $this->assertSame(0, HrSurvey::query()->count());

        $this->actingAsStaff($this->groupHr)->post(route('hr.surveys.store'), ['title' => 'Exit', 'kind' => HrSurvey::EXIT, ...$questions])->assertSessionHas('hr_status');
        $this->assertSame(1, HrSurvey::query()->count());
    }

    public function test_the_daily_send_follows_each_surveys_audience(): void
    {
        $today = LeaveDesk::today();
        $surveys = app(Surveys::class);
        $question = [['type' => HrSurveyQuestion::TEXT, 'label' => 'Anything to add?']];
        $groupExit = $surveys->create(['title' => 'Group exit', 'kind' => HrSurvey::EXIT], $question, $this->groupHr);
        $gulfExit = $surveys->create(['title' => 'Gulf exit', 'kind' => HrSurvey::EXIT, 'company_id' => $this->gulf->id], $question, $this->groupHr);
        $gulfJoiners = $surveys->create(['title' => 'Gulf joiners', 'kind' => HrSurvey::JOINER, 'send_day' => 30, 'company_id' => $this->gulf->id], $question, $this->groupHr);

        $gulfLeaver = $this->staffIn($this->gulf, 'Gus Leaving', ['resigned_on' => $today->toDateString()]);
        $omanLeaver = $this->staffIn($this->oman, 'Otto Leaving', ['resigned_on' => $today->toDateString()]);
        $gulfJoiner = $this->staffIn($this->gulf, 'Gwen New', ['joined_on' => $today->subDays(30)->toDateString()]);
        $omanJoiner = $this->staffIn($this->oman, 'Oscar New', ['joined_on' => $today->subDays(30)->toDateString()]);

        $surveys->sendDue($today);

        $invited = fn (User $person): array => HrSurveyInvitation::query()->where('user_id', $person->id)->pluck('survey_id')->all();
        $this->assertSame([$gulfExit->id], $invited($gulfLeaver), 'The most specific exit survey that covers the leaver.');
        $this->assertSame([$groupExit->id], $invited($omanLeaver));
        $this->assertSame([$gulfJoiners->id], $invited($gulfJoiner));
        $this->assertSame([], $invited($omanJoiner), 'A joiner outside the audience is not invited.');
    }

    public function test_named_answers_are_listed_only_for_the_people_hr_looks_after(): void
    {
        $surveys = app(Surveys::class);
        $survey = $surveys->create(['title' => 'Gulf pulse', 'kind' => 'pulse', 'company_id' => $this->gulf->id], [['type' => HrSurveyQuestion::TEXT, 'label' => 'How is it going?']], $this->groupHr);
        $responses = [];

        foreach ([$this->inGulf, $this->inOman] as $person) {
            $invitation = HrSurveyInvitation::query()->create([
                'survey_id' => $survey->id, 'user_id' => $person->id, 'send_key' => 'manual-test', 'sent_on' => LeaveDesk::today()->toDateString(),
                'closes_on' => LeaveDesk::today()->addWeek()->toDateString(), 'answered' => false,
            ]);
            $surveys->answer($invitation->fresh(), [$survey->questions()->value('id') => 'Fine'], $person);
            $responses[$person->id] = HrSurveyResponse::query()->where('invitation_id', $invitation->id)->sole();
        }

        $this->actingAsStaff($this->gulfHr)->get(route('hr.surveys.results', $survey))
            ->assertOk()->assertSee('Gail Gulf')->assertDontSee('Ola Oman');
        $this->actingAsStaff($this->gulfHr)->get(route('hr.surveys.response', [$survey, $responses[$this->inOman->id]]))->assertNotFound();
        $this->actingAsStaff($this->gulfHr)->get(route('hr.surveys.response', [$survey, $responses[$this->inGulf->id]]))->assertOk();
        $this->actingAsStaff($this->groupHr)->get(route('hr.surveys.results', $survey))
            ->assertOk()->assertSee('Gail Gulf')->assertSee('Ola Oman');
    }

    // 10. Scanner IDs not linked yet, and the imports, stay with group HR.

    public function test_unmatched_scanner_ids_and_imports_are_group_hr_only(): void
    {
        HrAttendanceDay::factory()->create(['scanner_user_id' => '555']);

        $this->actingAsStaff($this->gulfHr)->get(route('hr.attendance.index'))
            ->assertOk()->assertDontSee('Scanner IDs not linked');
        $this->actingAsStaff($this->groupHr)->get(route('hr.attendance.index'))
            ->assertOk()->assertSee('Scanner IDs not linked');

        $this->actingAsStaff($this->gulfHr)->put(route('hr.attendance.links.store'), ['links' => ['555' => $this->inGulf->id]])->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->put(route('hr.attendance.scanner-id.update', $this->inGulf), ['scanner_user_id' => '555'])
            ->assertSessionHas('hr_error');
        $this->assertNull($this->inGulf->employeeProfile()->value('scanner_user_id'));

        $this->actingAsStaff($this->gulfHr)->put(route('hr.attendance.scanner-id.update', $this->inGulf), ['scanner_user_id' => '556'])
            ->assertSessionHas('hr_status');
        $this->assertSame('556', $this->inGulf->employeeProfile()->value('scanner_user_id'));
    }

    // 11. People named by id are checked, and an out-of-scope match never shows a name.

    public function test_an_hr_partner_must_do_hr_for_the_persons_company(): void
    {
        $movements = app(Movements::class);
        $raise = fn (User $actor, array $fields) => $movements->raise($this->inGulf, ['kind' => 'role_change', 'effective_on' => LeaveDesk::today()->toDateString(), 'reason' => 'Review', 'fields' => $fields], $actor);

        try {
            $raise($this->gulfHr, ['hr_partner_id' => $this->omanHr->id]);
            $this->fail('An HR partner from another company was accepted.');
        } catch (LeaveDenied $denied) {
            $this->assertStringContainsString('HR partner', $denied->getMessage());
        }

        $this->assertNotNull($raise($this->gulfHr, ['hr_partner_id' => $this->gulfPayHr->id]));

        $machine = User::factory()->role(Role::MachineService)->create();
        $this->expectException(LeaveDenied::class);
        $raise($this->gulfPayHr, ['dotted_line_id' => $machine->id]);
    }

    public function test_an_out_of_scope_email_in_a_leave_import_reads_like_a_missing_account(): void
    {
        $day = LeaveDesk::today()->subDays(10)->toDateString();
        $checked = app(PastLeave::class)->check([
            ['row' => 2, 'cells' => ['email' => $this->inOman->email, 'leave_type' => 'annual', 'from' => $day, 'to' => $day]],
            ['row' => 3, 'cells' => ['email' => 'nobody@example.test', 'leave_type' => 'annual', 'from' => $day, 'to' => $day]],
        ], $this->gulfHr);

        [$outside, $missing] = $checked['rows'];
        $this->assertSame($missing['problems'], $outside['problems']);
        $this->assertContains('No '.app(Branding::class)->productName().' account with this email.', $outside['problems']);
        $this->assertNotSame('Ola Oman', $outside['name']);
        $this->assertNull($outside['user_id']);
    }

    public function test_the_people_list_names_a_manager_filter_only_inside_the_reach(): void
    {
        $omanBoss = User::factory()->role(Role::Employee)->create(['name' => 'Bertha Bossoman']);
        EmployeeProfile::query()->create(['user_id' => $omanBoss->id, 'company_id' => $this->oman->id]);
        $this->inOman->forceFill(['reports_to_id' => $omanBoss->id])->save();

        $this->actingAsStaff($this->gulfHr)->get(route('hr.people.index', ['manager_id' => $omanBoss->id]))
            ->assertOk()->assertDontSee('Bertha Bossoman');
        $this->actingAsStaff($this->groupHr)->get(route('hr.people.index', ['manager_id' => $omanBoss->id]))
            ->assertOk()->assertSee('Bertha Bossoman');
    }

    public function test_scoped_hr_replaces_only_someone_they_look_after(): void
    {
        $this->inOman->employeeProfile()->update(['left_on' => '2026-11-30']);
        $input = ['title' => 'Clerk', 'company_id' => $this->gulf->id, 'reason' => 'replacement', 'headcount' => 1, 'employment_type' => 'employee'];

        $this->actingAsStaff($this->gulfHr)->post(route('hr.hiring.requisitions.store'), [...$input, 'replaces_user_id' => $this->inOman->id])
            ->assertSessionHas('hr_error', 'Choose the person being replaced from the people you look after.');
        $this->assertSame(0, HrRequisition::query()->where('replaces_user_id', $this->inOman->id)->count());

        $this->actingAsStaff($this->gulfHr)->post(route('hr.hiring.requisitions.store'), [...$input, 'replaces_user_id' => $this->inGulf->id])
            ->assertRedirect();
        $this->assertSame(1, HrRequisition::query()->where('replaces_user_id', $this->inGulf->id)->count());
    }

    // 12. A budget's cost centre belongs to its company.

    public function test_a_budget_takes_only_a_cost_centre_of_its_company(): void
    {
        $omanCentre = HrCostCentre::factory()->create(['company_id' => $this->oman->id]);
        $gulfCentre = HrCostCentre::factory()->create(['company_id' => $this->gulf->id]);
        $budget = ['year' => 2027, 'company_id' => $this->gulf->id, 'headcount' => 3, 'annual_cost' => 1000, 'currency' => 'USD'];

        $this->actingAsStaff($this->groupHr)->post(route('hr.payroll.budgets.store'), [...$budget, 'cost_centre_id' => $omanCentre->id])
            ->assertSessionHas('hr_error');
        $this->actingAsStaff($this->groupHr)->post(route('hr.payroll.budgets.store'), [...$budget, 'cost_centre_id' => $gulfCentre->id])
            ->assertSessionHas('hr_status');
    }

    // 15. A company with grants on it cannot be deleted, so nobody silently becomes HR for the whole group.

    public function test_a_company_named_in_a_grant_cannot_be_deleted(): void
    {
        $this->expectException(QueryException::class);

        $this->gulf->delete();
    }

    public function test_a_document_someone_sent_for_a_check_is_their_own_hrs_alone(): void
    {
        $sent = HrDocumentSubmission::factory()->create(['user_id' => $this->inOman->id]);

        $this->actingAsStaff($this->gulfHr)->get(route('hr.index'))->assertOk()->assertDontSee('Documents to check');
        $this->actingAsStaff($this->gulfHr)->get(route('documents.view', $sent->document_id))->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->put(route('hr.document-checks.decide', $sent), ['decision' => 'approve']);
        $this->assertSame(HrDocumentSubmission::WAITING, $sent->refresh()->status);

        $this->actingAsStaff($this->omanHr)->get(route('hr.index'))->assertOk()->assertSee('Documents to check (1)');
        $this->actingAsStaff($this->omanHr)->put(route('hr.document-checks.decide', $sent), ['decision' => 'approve'])->assertSessionHasNoErrors();
        $this->assertSame(HrDocumentSubmission::APPROVED, $sent->refresh()->status);
    }
}
