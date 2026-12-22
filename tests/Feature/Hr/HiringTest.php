<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Checklists;
use App\Hr\Hiring\OfferLetterTemplate;
use App\Hr\Hiring\Offers;
use App\Hr\Hiring\SalaryCheck;
use App\Hr\HrAccess;
use App\Hr\HrPages;
use App\Models\Department;
use App\Models\Document;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\HrApplication;
use App\Models\HrCandidate;
use App\Models\HrCompany;
use App\Models\HrGrade;
use App\Models\HrInterview;
use App\Models\HrInterviewEvaluation;
use App\Models\HrOffer;
use App\Models\HrReferralReward;
use App\Models\HrRequisition;
use App\Models\User;
use App\Notifications\HrNotice;
use App\Settings\SettingsStore;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Hiring: requisitions and their approval, candidates and who sees them, interviews, offers and the hand-off. */
class HiringTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $hr2;

    private User $boss;

    private User $manager;

    private User $report;

    private User $staff;

    private HrCompany $company;

    private HrGrade $grade;

    private Department $department;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-02-02 06:00:00', 'UTC'));
        Storage::fake(config('hr.documents.disk'));

        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->hr2 = User::factory()->role(Role::HumanResources)->create(['name' => 'Hadi HR']);
        $this->boss = User::factory()->role(Role::Manager)->create(['name' => 'Bilal Boss']);
        $this->manager = User::factory()->role(Role::Manager)->reportsTo($this->boss)->create(['name' => 'Mona Manager']);
        $this->report = User::factory()->role(Role::Employee)->reportsTo($this->manager)->create(['name' => 'Rami Report']);
        $this->staff = User::factory()->role(Role::Employee)->create(['name' => 'Sami Staff']);
        $this->company = HrCompany::factory()->create(['name' => 'Westwind Trading LLC', 'country' => 'AE', 'currency' => 'EUR']);
        $this->grade = HrGrade::factory()->create(['code' => 'F', 'name' => 'Grade F', 'notice_months' => 2]);
        $this->department = Department::factory()->create(['name' => 'Sales']);
    }

    public function test_a_requisition_goes_to_the_manager_then_hr_and_nobody_approves_their_own(): void
    {
        $this->actingAsStaff($this->manager)->post(route('hr.hiring.requisitions.store'), [
            'title' => 'Sales executive', 'department_id' => $this->department->id, 'company_id' => $this->company->id,
            'grade_id' => $this->grade->id, 'reason' => 'new', 'headcount' => 2, 'budget_monthly' => '4000',
            'employment_type' => 'employee', 'description' => 'Sell our services.', 'hiring_manager_id' => $this->staff->id,
        ])->assertRedirect();

        $requisition = HrRequisition::query()->sole();
        $this->assertSame(HrRequisition::DRAFT, $requisition->status);
        $this->assertSame($this->manager->id, $requisition->hiring_manager_id, 'Someone outside HR always hires for themselves.');
        $this->assertSame('4000.00', $requisition->budget_monthly);
        $this->assertNotSame('4000.00', DB::table('hr_requisitions')->value('budget_monthly'));

        $this->actingAsStaff($this->manager)->post(route('hr.hiring.requisitions.submit', $requisition))->assertSessionHas('hr_status');
        $requisition->refresh();
        $this->assertSame(HrRequisition::WAITING, $requisition->status);
        $this->assertSame(HrRequisition::STEP_MANAGER, $requisition->approval_step);
        $this->assertSame($this->boss->id, $requisition->manager_approver_id);
        $bell = $this->boss->unreadNotifications()->sole();
        $this->assertSame(HrNotice::REQUISITION_WAITING, $bell->data['kind']);
        $this->assertSame(0, $this->hr->unreadNotifications()->count(), 'HR is asked only after the manager.');

        $decide = fn (User $user, string $action, ?string $note = null) => $this->actingAsStaff($user)
            ->put(route('hr.hiring.requisitions.decide', $requisition), ['action' => $action, 'note' => $note]);

        $decide($this->manager, 'approve')->assertSessionHas('hr_error', 'Someone else approves a requisition you raised.');
        $decide($this->hr, 'approve')->assertSessionHas('hr_error', 'This requisition is waiting for Bilal Boss first.');
        $this->assertSame(HrRequisition::STEP_MANAGER, $requisition->fresh()->approval_step);

        $decide($this->boss, 'approve')->assertSessionHas('hr_status', 'Approved. It now goes to HR.');
        $requisition->refresh();
        $this->assertSame(HrRequisition::STEP_HR, $requisition->approval_step);
        $this->assertSame(HrNotice::REQUISITION_WAITING, $this->hr->unreadNotifications()->sole()->data['kind']);
        $this->assertSame(1, $this->hr2->unreadNotifications()->count());

        $decide($this->boss, 'approve')->assertSessionHas('hr_error', 'Only HR approves a requisition at this step.');
        $decide($this->hr, 'approve')->assertSessionHas('hr_status', 'Approved. Candidates can now be added.');
        $this->assertSame(HrRequisition::APPROVED, $requisition->fresh()->status);
        $decided = $this->manager->unreadNotifications()->sole();
        $this->assertSame(HrNotice::REQUISITION_DECIDED, $decided->data['kind']);
        $this->assertSame('Requisition approved: Sales executive', $decided->data['title']);
    }

    public function test_hr_raising_a_requisition_with_no_manager_needs_another_person_in_hr(): void
    {
        $this->actingAsStaff($this->hr)->post(route('hr.hiring.requisitions.store'), [
            'title' => 'HR assistant', 'reason' => 'new', 'headcount' => 1, 'employment_type' => 'employee', 'hiring_manager_id' => $this->manager->id,
        ])->assertRedirect();
        $requisition = HrRequisition::query()->sole();
        $this->assertSame($this->manager->id, $requisition->hiring_manager_id);

        $this->actingAsStaff($this->hr)->post(route('hr.hiring.requisitions.submit', $requisition));
        $this->assertSame(HrRequisition::STEP_HR, $requisition->fresh()->approval_step);
        $this->assertSame(0, $this->hr->unreadNotifications()->count());

        $this->actingAsStaff($this->hr)->put(route('hr.hiring.requisitions.decide', $requisition), ['action' => 'approve'])
            ->assertSessionHas('hr_error', 'Someone else approves a requisition you raised.');
        $this->actingAsStaff($this->hr2)->put(route('hr.hiring.requisitions.decide', $requisition), ['action' => 'decline'])
            ->assertSessionHasErrors('note');
        $this->actingAsStaff($this->hr2)->put(route('hr.hiring.requisitions.decide', $requisition), ['action' => 'decline', 'note' => 'No budget this year.'])
            ->assertSessionHas('hr_status');
        $this->assertSame(HrRequisition::DECLINED, $requisition->fresh()->status);
    }

    public function test_a_replacement_names_the_leaver(): void
    {
        $this->actingAsStaff($this->manager)->post(route('hr.hiring.requisitions.store'), [
            'title' => 'Sales executive', 'reason' => 'replacement', 'headcount' => 1, 'employment_type' => 'employee',
        ])->assertSessionHas('hr_error', 'Choose the person who left and is being replaced.');
        $this->assertSame(0, HrRequisition::query()->count());
    }

    public function test_a_manager_replaces_only_their_own_former_reports(): void
    {
        $ownLeaver = User::factory()->role($this->report->role)->reportsTo($this->manager)->create(['name' => 'Lina Leaver', 'is_active' => false]);
        $otherLeaver = User::factory()->role($this->report->role)->reportsTo($this->boss)->create(['name' => 'Omar Elsewhere', 'is_active' => false]);
        EmployeeProfile::factory()->create(['user_id' => $ownLeaver->id, 'left_on' => '2027-01-15']);
        EmployeeProfile::factory()->create(['user_id' => $otherLeaver->id, 'left_on' => '2027-01-20']);
        $raise = fn (User $leaver) => $this->actingAsStaff($this->manager)->post(route('hr.hiring.requisitions.store'), [
            'title' => 'Sales executive', 'reason' => 'replacement', 'replaces_user_id' => $leaver->id, 'headcount' => 1, 'employment_type' => 'employee',
        ]);

        $this->actingAsStaff($this->manager)->get(route('hr.hiring.index'))->assertOk()
            ->assertViewHas('leavers', fn ($leavers): bool => $leavers->pluck('id')->all() === [$ownLeaver->id]);
        $this->actingAsStaff($this->hr)->get(route('hr.hiring.index'))->assertOk()
            ->assertViewHas('leavers', fn ($leavers): bool => $leavers->pluck('id')->sort()->values()->all() === [$ownLeaver->id, $otherLeaver->id]);

        $raise($otherLeaver)->assertSessionHas('hr_error', 'Choose the person being replaced from the people who reported to you.');
        $this->assertSame(0, HrRequisition::query()->count());

        $raise($ownLeaver)->assertSessionHas('hr_status');
        $this->assertSame($ownLeaver->id, HrRequisition::query()->sole()->replaces_user_id);
    }

    public function test_staff_without_a_team_do_not_see_hiring(): void
    {
        $requisition = HrRequisition::factory()->approved()->create(['requested_by' => $this->manager->id]);

        $this->actingAsStaff($this->staff)->get(route('hr.hiring.index'))->assertForbidden();
        $this->actingAsStaff($this->staff)->post(route('hr.hiring.requisitions.store'), ['title' => 'X', 'reason' => 'new', 'headcount' => 1, 'employment_type' => 'employee'])->assertForbidden();
        $this->actingAsStaff($this->staff)->get(route('hr.hiring.requisitions.show', $requisition))->assertForbidden();
        $this->actingAsStaff($this->report)->get(route('hr.hiring.requisitions.show', $requisition))->assertForbidden();

        $labels = fn (User $user): array => array_column(app(HrPages::class)->for($user), 'label');
        $this->assertNotContains('Hiring', $labels($this->staff));
        $this->assertContains('Hiring', $labels($this->manager));
        $this->assertContains('Hiring', $labels($this->hr));

        $application = HrApplication::factory()->create(['requisition_id' => $requisition->id]);
        $interview = HrInterview::query()->create(['application_id' => $application->id, 'scheduled_at' => '2027-02-10 10:00:00', 'mode' => 'video']);
        $interview->evaluations()->create(['user_id' => $this->staff->id]);

        $this->assertContains('Hiring', array_column((new HrPages(app(HrAccess::class)))->for($this->staff), 'label'), 'An interviewer sees the link.');
        $this->actingAsStaff($this->staff)->get(route('hr.hiring.index'))->assertOk()->assertSee('My interviews')->assertDontSee('Raise a requisition');
    }

    public function test_candidate_details_are_hidden_from_staff_and_from_interviewers_of_other_requisitions(): void
    {
        $mine = HrRequisition::factory()->approved()->create(['title' => 'Sales executive', 'requested_by' => $this->manager->id, 'hiring_manager_id' => $this->manager->id]);
        $other = HrRequisition::factory()->approved()->create(['title' => 'Accountant', 'requested_by' => $this->hr->id, 'hiring_manager_id' => $this->hr->id]);

        $this->actingAsStaff($this->hr)->post(route('hr.hiring.candidates.store'), [
            'name' => 'Clara Candidate', 'email' => 'Clara@Example.test', 'phone' => '+971 55 123 4567', 'source' => 'job_board',
            'requisition_id' => $mine->id,
            'cv' => UploadedFile::fake()->createWithContent('cv.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF"),
        ])->assertRedirect();
        $candidate = HrCandidate::query()->sole();
        $this->assertSame('clara@example.test', $candidate->email);
        $this->assertNotSame('+971 55 123 4567', DB::table('hr_candidates')->value('phone'));
        $ours = $candidate->applications()->sole();
        $this->assertSame('new', $ours->stage);
        $theirs = HrApplication::factory()->create(['requisition_id' => $other->id, 'candidate_id' => HrCandidate::factory()->create(['name' => 'Omar Outsider'])->id]);

        $interview = HrInterview::query()->create(['application_id' => $ours->id, 'scheduled_at' => '2027-02-10 10:00:00', 'mode' => 'video']);
        $interview->evaluations()->create(['user_id' => $this->staff->id]);

        $this->actingAsStaff($this->staff)->get(route('hr.hiring.applications.show', $ours))->assertOk()->assertSee('+971 55 123 4567');
        $this->actingAsStaff($this->staff)->get(route('hr.hiring.applications.show', $theirs))->assertForbidden();
        $this->actingAsStaff($this->staff)->get(route('hr.hiring.requisitions.show', $other))->assertForbidden();
        $this->actingAsStaff($this->report)->get(route('hr.hiring.applications.show', $ours))->assertForbidden();
        $this->actingAsStaff($this->manager)->get(route('hr.hiring.applications.show', $ours))->assertOk()->assertSee('Clara Candidate');
        $this->actingAsStaff($this->manager)->get(route('hr.hiring.applications.show', $theirs))->assertForbidden();
        $this->actingAsStaff($this->manager)->get(route('hr.hiring.requisitions.show', $mine))->assertOk()->assertSee('Clara Candidate')->assertDontSee('Omar Outsider');

        $cv = Document::query()->where('category', 'hr_candidate')->sole();
        $this->assertTrue(Gate::forUser($this->hr)->allows('view-document', $cv));
        $this->assertTrue(Gate::forUser($this->manager)->allows('view-document', $cv), 'The hiring manager opens the CV.');
        $this->assertFalse(Gate::forUser($this->staff)->allows('view-document', $cv), 'An interviewer does not.');
        $this->assertFalse(Gate::forUser($this->report)->allows('view-document', $cv));
    }

    public function test_staff_cannot_do_hr_s_part(): void
    {
        $application = HrApplication::factory()->create();

        $this->actingAsStaff($this->manager)->post(route('hr.hiring.candidates.store'), ['name' => 'X', 'email' => 'x@example.test', 'source' => 'direct'])->assertForbidden();
        $this->actingAsStaff($this->manager)->put(route('hr.hiring.applications.stage', $application), ['stage' => 'screening'])->assertForbidden();
        $this->actingAsStaff($this->manager)->post(route('hr.hiring.offers.store', $application), [])->assertForbidden();
        $this->actingAsStaff($this->manager)->post(route('hr.hiring.applications.onboard', $application))->assertForbidden();
        $this->actingAsStaff($this->manager)->put(route('hr.hiring.settings'), ['referral_rate' => 50, 'clawback_months' => 0])->assertForbidden();

        $this->actingAsStaff($this->hr)->put(route('hr.hiring.applications.stage', $application), ['stage' => 'hired'])
            ->assertSessionHas('hr_error', 'An application becomes hired when onboarding is started from an accepted offer.');
        $this->actingAsStaff($this->hr)->post(route('hr.hiring.candidates.store'), ['name' => 'Rae', 'email' => 'rae@example.test', 'source' => 'referral'])
            ->assertSessionHasErrors('referred_by');
    }

    public function test_an_interviewer_sees_only_their_interviews_and_fills_in_their_own_evaluation(): void
    {
        $requisition = HrRequisition::factory()->approved()->create(['requested_by' => $this->manager->id, 'hiring_manager_id' => $this->manager->id]);
        $application = HrApplication::factory()->create(['requisition_id' => $requisition->id]);

        $this->actingAsStaff($this->hr)->post(route('hr.hiring.interviews.store', $application), [
            'scheduled_at' => '2027-02-10T10:00', 'mode' => 'video', 'interviewers' => [$this->staff->id, $this->report->id],
        ])->assertSessionHas('hr_status');
        $this->actingAsStaff($this->hr)->post(route('hr.hiring.interviews.store', $application), [
            'scheduled_at' => '2027-02-12T15:30', 'mode' => 'in_person', 'interviewers' => [$this->report->id],
        ]);
        [$first, $second] = HrInterview::query()->orderBy('id')->get()->all();
        $this->assertSame('interview', $application->fresh()->stage);
        $this->assertSame(HrNotice::INTERVIEW_ASSIGNED, $this->staff->unreadNotifications()->sole()->data['kind']);

        $this->actingAsStaff($this->staff)->get(route('hr.hiring.applications.show', $application))->assertOk()
            ->assertSee('10 Feb 2027, 10:00')->assertDontSee('12 Feb 2027, 15:30')->assertSee('Fill in my evaluation')->assertDontSee('Average score');

        $ratings = ['Role skills' => 4, 'Communication' => 5, 'Culture fit' => 3, 'Motivation' => 4];
        $this->actingAsStaff($this->staff)->put(route('hr.hiring.interviews.evaluate', $second), ['ratings' => $ratings, 'recommendation' => 'hire'])->assertForbidden();
        $this->actingAsStaff($this->staff)->put(route('hr.hiring.interviews.evaluate', $first), ['ratings' => ['Role skills' => 4], 'recommendation' => 'hire'])
            ->assertSessionHas('hr_error', 'Rate every criterion from 1 to 5.');
        $this->actingAsStaff($this->staff)->put(route('hr.hiring.interviews.evaluate', $first), ['ratings' => $ratings, 'recommendation' => 'hire', 'comments' => 'Strong on customer accounts.'])
            ->assertSessionHas('hr_status');
        $this->actingAsStaff($this->report)->put(route('hr.hiring.interviews.evaluate', $first), ['ratings' => array_fill_keys(array_keys($ratings), 2), 'recommendation' => 'no', 'comments' => 'Report secret note.']);

        $evaluation = HrInterviewEvaluation::query()->where('user_id', $this->staff->id)->sole();
        $this->assertSame(4, $evaluation->ratings['Role skills']);
        $this->assertSame('Strong on customer accounts.', $evaluation->comments);
        $this->assertNotSame('Strong on customer accounts.', DB::table('hr_interview_evaluations')->where('id', $evaluation->id)->value('comments'));

        $this->actingAsStaff($this->staff)->get(route('hr.hiring.applications.show', $application))->assertOk()
            ->assertSee('Strong on customer accounts.')->assertDontSee('Report secret note.');
        $this->actingAsStaff($this->hr)->get(route('hr.hiring.applications.show', $application))->assertOk()
            ->assertSee('Average score')->assertSee('3.00 / 5')->assertSee('Report secret note.')->assertSee('12 Feb 2027, 15:30');
    }

    public function test_an_offer_above_the_range_needs_a_second_person_in_hr(): void
    {
        $this->app->instance(SalaryCheck::class, new class extends SalaryCheck
        {
            protected function rangeFor(?HrCompany $company, ?HrGrade $grade): ?array
            {
                return ['currency' => 'EUR', 'min' => 1000.0, 'mid' => 2000.0, 'max' => 3000.0];
            }
        });

        $requisition = HrRequisition::factory()->approved()->create(['title' => 'Sales executive', 'company_id' => $this->company->id, 'grade_id' => $this->grade->id, 'requested_by' => $this->manager->id]);
        $application = HrApplication::factory()->create(['requisition_id' => $requisition->id, 'stage' => 'interview']);

        $this->actingAsStaff($this->hr)->get(route('hr.hiring.applications.show', $application))->assertOk()->assertSee('Prepare an offer')->assertSee('(2 months notice)', false);

        $offer = fn (array $pay) => $this->actingAsStaff($this->hr)->post(route('hr.hiring.offers.store', $application), [
            'company_id' => $this->company->id, 'grade_id' => $this->grade->id, 'designation' => 'Sales executive',
            'start_on' => '2027-03-01', 'probation_months' => 6, ...$pay,
        ]);
        $offer(['basic' => 2500, 'housing' => 1000])->assertSessionHas('hr_status');

        $above = HrOffer::query()->sole();
        $this->assertSame('above', $above->range_check);
        $this->assertSame('EUR', $above->currency);
        $this->assertSame(2, $above->notice_months);
        $this->assertSame('offer', $application->fresh()->stage);

        $offer(['basic' => 2000])->assertSessionHas('hr_error', 'This candidate already has an open offer. Withdraw it before preparing another.');

        $this->actingAsStaff($this->hr)->put(route('hr.hiring.offers.update', $above), ['action' => 'send', 'body' => 'Welcome.'])
            ->assertSessionHas('hr_error', 'This offer is draft.');
        $this->actingAsStaff($this->hr)->put(route('hr.hiring.offers.update', $above), ['action' => 'approve'])
            ->assertSessionHas('hr_error', 'This offer is above the salary range, so someone else in HR, or an administrator, approves it.');
        $this->assertSame(HrOffer::DRAFT, $above->fresh()->status);
        $this->actingAsStaff($this->hr2)->put(route('hr.hiring.offers.update', $above), ['action' => 'approve'])->assertSessionHas('hr_status');
        $this->assertSame(HrOffer::APPROVED, $above->fresh()->status);
        $this->assertSame($this->hr2->id, $above->fresh()->approved_by);

        // An offer inside the range is approved by the person who prepared it.
        $this->actingAsStaff($this->hr)->put(route('hr.hiring.offers.update', $above), ['action' => 'withdraw']);
        $offer(['basic' => 2000])->assertSessionHas('hr_status');
        $inside = HrOffer::query()->where('status', HrOffer::DRAFT)->sole();
        $this->assertSame('inside', $inside->range_check);
        $this->actingAsStaff($this->hr)->put(route('hr.hiring.offers.update', $inside), ['action' => 'approve'])->assertSessionHas('hr_status');
        $this->assertSame(HrOffer::APPROVED, $inside->fresh()->status);
    }

    public function test_without_salary_ranges_the_check_says_so_and_does_not_block(): void
    {
        $check = app(SalaryCheck::class)->check($this->company, $this->grade, 99999.0, 'EUR');
        $this->assertSame('none', $check['status']);
        $this->assertSame('No salary range set up yet', $check['text']);
    }

    public function test_the_offer_letter_is_issued_only_once_every_placeholder_is_filled(): void
    {
        $this->actingAsStaff($this->hr)->put(route('hr.hiring.settings'), [
            'templates' => ['default' => 'Dear {name}, welcome.', 'AE' => "Dear {name},\n\nYou join {company} as {designation} on {start_date} for {currency} {gross} a month, with {probation_months} months probation and {notice} notice. Visa: [visa terms]."],
            'referral_rate' => 2.5, 'clawback_months' => 6,
        ])->assertSessionHas('hr_status');

        $requisition = HrRequisition::factory()->approved()->create(['company_id' => $this->company->id, 'grade_id' => $this->grade->id]);
        $candidate = HrCandidate::factory()->create(['name' => 'Clara Candidate']);
        $application = HrApplication::factory()->create(['requisition_id' => $requisition->id, 'candidate_id' => $candidate->id, 'stage' => 'offer']);
        $offer = HrOffer::query()->create([
            'application_id' => $application->id, 'company_id' => $this->company->id, 'grade_id' => $this->grade->id, 'designation' => 'Sales executive',
            'start_on' => '2027-03-01', 'probation_months' => 6, 'notice_months' => 2, 'currency' => 'EUR', 'basic' => '3000.00', 'housing' => '500.00',
            'transport' => '0.00', 'other' => '0.00', 'range_check' => 'none', 'status' => HrOffer::APPROVED, 'prepared_by' => $this->hr->id,
        ]);

        $this->actingAsStaff($this->hr)->get(route('hr.hiring.applications.show', $application))->assertOk()
            ->assertSee('You join Westwind Trading LLC as Sales executive on 1 March 2027 for EUR 3,500.00 a month, with 6 months probation and 2 months notice. Visa: [visa terms].');

        $send = fn (string $body) => $this->actingAsStaff($this->hr)->put(route('hr.hiring.offers.update', $offer), ['action' => 'send', 'body' => $body]);
        $refusal = 'Fill in or remove the parts in {curly brackets} and [square brackets] before issuing the offer letter.';
        $send('Dear {name}, welcome.')->assertSessionHas('hr_error', $refusal);
        $send('Dear Clara. Visa: [visa terms].')->assertSessionHas('hr_error', $refusal);
        $this->assertSame(HrOffer::APPROVED, $offer->fresh()->status);

        $send("Dear Clara,\n\nWelcome aboard.")->assertSessionHas('hr_status');
        $this->assertSame(HrOffer::SENT, $offer->fresh()->status);
        $this->assertNotSame("Dear Clara,\n\nWelcome aboard.", DB::table('hr_offers')->value('letter_body'));

        $this->actingAsStaff($this->hr)->get(route('hr.hiring.offers.download', $offer))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAsStaff($this->manager)->get(route('hr.hiring.offers.download', $offer))->assertForbidden();
    }

    public function test_starting_onboarding_creates_the_account_and_fills_the_file_pay_and_checklist_once(): void
    {
        $requisition = HrRequisition::factory()->approved()->create([
            'company_id' => $this->company->id, 'grade_id' => $this->grade->id, 'department_id' => $this->department->id,
            'requested_by' => $this->manager->id, 'hiring_manager_id' => $this->manager->id, 'headcount' => 1,
        ]);
        $candidate = HrCandidate::factory()->create(['name' => 'Nadia New', 'email' => 'Nadia.New@Example.test', 'source' => 'referral', 'referred_by' => $this->report->id]);
        $application = HrApplication::factory()->create(['requisition_id' => $requisition->id, 'candidate_id' => $candidate->id, 'stage' => 'offer']);
        $offer = $this->acceptedOffer($application);
        $onboard = fn (array $data = []) => $this->actingAsStaff($this->hr)->post(route('hr.hiring.applications.onboard', $application), $data);

        $this->actingAsStaff($this->hr)->get(route('hr.hiring.applications.show', $application))->assertOk()->assertSee('Start onboarding')->assertDontSee('System Administrator');
        $onboard()->assertSessionHas('hr_error', 'Choose the role of the new account.');
        $onboard(['role' => Role::Administrator->value])->assertSessionHas('hr_error', 'You cannot give a new account the role System Administrator. A role that does HR work, or an executive role, is given by HR for the whole group or on the Staff accounts page.');
        $this->assertSame(0, User::query()->where('email', 'nadia.new@example.test')->count());

        $onboard(['role' => Role::Employee->value])->assertSessionHas('hr_status')->assertSessionHas('hiring.setup_url');

        $person = User::query()->where('email', 'nadia.new@example.test')->sole();
        $this->assertSame('Nadia New', $person->name);
        $this->assertSame(Role::Employee, $person->role);
        $this->assertSame($this->manager->id, $person->reports_to_id);
        $this->assertSame($this->department->id, $person->department_id);
        $profile = EmployeeProfile::query()->where('user_id', $person->id)->sole();
        $this->assertSame($this->company->id, $profile->company_id);
        $this->assertSame($this->grade->id, $profile->grade_id);
        $this->assertSame('Sales executive', $profile->designation);
        $this->assertSame('2027-03-01', $profile->joined_on->toDateString());
        $this->assertSame('2027-09-01', $profile->probation_ends_on->toDateString());
        $this->assertNotNull($profile->employee_no);
        $pay = EmployeePay::query()->where('user_id', $person->id)->sole();
        $this->assertSame('2027-03-01', $pay->effective_on->toDateString());
        $this->assertSame('EUR', $pay->currency);
        $this->assertSame(3500.0, $pay->gross());
        $steps = count(Checklists::DEFAULTS['onboarding']);
        $this->assertSame($steps, $person->employeeTasks()->where('kind', 'onboarding')->count());

        $application->refresh();
        $this->assertSame('hired', $application->stage);
        $this->assertSame($person->id, $application->hired_user_id);
        $this->assertSame(HrRequisition::CLOSED, $requisition->fresh()->status);
        $this->assertSame('filled', $requisition->fresh()->closed_reason);
        $reward = HrReferralReward::query()->sole();
        $this->assertSame($this->report->id, $reward->referrer_id);
        $this->assertSame('2.00', $reward->rate);
        $this->assertSame('pending', $reward->status);

        $onboard(['role' => Role::Employee->value])->assertSessionHas('hr_error', 'Onboarding has already been started for this candidate.');
        $this->assertSame(1, User::query()->where('email', 'nadia.new@example.test')->count());
        $this->assertSame(1, EmployeePay::query()->where('user_id', $person->id)->count());
        $this->assertSame($steps, $person->employeeTasks()->count());
        $this->assertSame(1, HrReferralReward::query()->count());
        $this->assertSame($offer->id, HrOffer::query()->sole()->id);
    }

    public function test_starting_onboarding_uses_an_existing_account_with_the_same_email(): void
    {
        $existing = User::factory()->role(Role::Employee)->create(['email' => 'omar@example.test', 'name' => 'Omar Existing']);
        $requisition = HrRequisition::factory()->approved()->create(['company_id' => $this->company->id, 'grade_id' => $this->grade->id, 'hiring_manager_id' => $this->manager->id, 'requested_by' => $this->manager->id, 'headcount' => 2]);
        $application = HrApplication::factory()->create([
            'requisition_id' => $requisition->id,
            'candidate_id' => HrCandidate::factory()->create(['email' => 'OMAR@example.test', 'source' => 'referral', 'referred_by' => $this->manager->id])->id,
            'stage' => 'offer',
        ]);
        $this->acceptedOffer($application);
        $users = User::query()->count();

        $this->actingAsStaff($this->hr)->get(route('hr.hiring.applications.show', $application))->assertOk()->assertSee('This is Omar Existing, an existing account');
        $this->actingAsStaff($this->hr)->post(route('hr.hiring.applications.onboard', $application))
            ->assertSessionHas('hr_error', 'OMAR@example.test already belongs to Omar Existing. Tick the box to confirm this is the person you are hiring, or correct the candidate\'s email.');
        $this->assertNull($application->fresh()->hired_user_id);

        $this->actingAsStaff($this->hr)->post(route('hr.hiring.applications.onboard', $application), ['confirm_account' => $existing->id])
            ->assertSessionHas('hr_status')->assertSessionMissing('hiring.setup_url');

        $this->assertSame($users, User::query()->count());
        $this->assertSame($existing->id, $application->fresh()->hired_user_id);
        $this->assertSame(Role::Employee, $existing->fresh()->role);
        $this->assertSame($this->manager->id, $existing->fresh()->reports_to_id);
        $this->assertSame(1, EmployeePay::query()->where('user_id', $existing->id)->count());
        $this->assertSame(HrRequisition::APPROVED, $requisition->fresh()->status, 'One of two places is filled.');
        $this->assertSame(0, HrReferralReward::query()->count(), 'The hiring manager is not rewarded for referring to their own requisition.');
    }

    public function test_a_hire_who_leaves_within_the_clawback_period_is_flagged(): void
    {
        $hire = User::factory()->role(Role::Employee)->create(['name' => 'Lina Leaver']);
        EmployeeProfile::factory()->create(['user_id' => $hire->id, 'joined_on' => '2027-01-01', 'left_on' => '2027-04-15']);
        $application = HrApplication::factory()->create(['stage' => 'hired', 'hired_user_id' => $hire->id]);
        $reward = HrReferralReward::query()->create(['application_id' => $application->id, 'referrer_id' => $this->report->id, 'hired_user_id' => $hire->id, 'rate' => '2.00', 'clawback_months' => 6, 'status' => 'approved']);

        $this->actingAsStaff($this->hr)->get(route('hr.hiring.index'))->assertOk()
            ->assertSee('Referral rewards')->assertSee('Left on 15 Apr 2027, within 6 months of joining. Claw the reward back.');

        $this->actingAsStaff($this->report)->put(route('hr.hiring.referrals.update', $reward), ['status' => 'paid'])->assertForbidden();
        $this->actingAsStaff($this->hr)->put(route('hr.hiring.referrals.update', $reward), ['status' => 'clawed_back', 'amount' => '120', 'note' => 'Left early.'])->assertSessionHas('hr_status');
        $this->assertSame('clawed_back', $reward->fresh()->status);
        $this->assertSame('120.00', $reward->fresh()->amount);
        $this->actingAsStaff($this->hr)->get(route('hr.hiring.index'))->assertOk()->assertDontSee('Claw the reward back.');
    }

    public function test_pages_render_for_hr_and_for_a_manager(): void
    {
        $requisition = HrRequisition::factory()->approved()->create(['title' => 'Ops coordinator', 'description' => 'Run the desk.', 'location' => 'Dubai', 'requested_by' => $this->manager->id, 'hiring_manager_id' => $this->manager->id]);
        $application = HrApplication::factory()->create(['requisition_id' => $requisition->id]);

        $this->actingAsStaff($this->hr)->get(route('hr.hiring.index'))->assertOk()
            ->assertSee('Requisitions')->assertSee('Add a candidate')->assertSee('Offer letters and referral rules')->assertSee('Ops coordinator');
        $this->actingAsStaff($this->manager)->get(route('hr.hiring.index'))->assertOk()
            ->assertSee('Raise a requisition')->assertSee('My requisitions')->assertDontSee('Add a candidate');
        $this->actingAsStaff($this->manager)->get(route('hr.hiring.requisitions.show', $requisition))->assertOk()
            ->assertSee('Job advert')->assertSee("Ops coordinator\nDubai", false)->assertSee('Headcount and budget check');
        $this->actingAsStaff($this->hr)->get(route('hr.hiring.requisitions.show', $requisition))->assertOk()->assertSee('What interviewers rate')->assertSee('Role skills');
        $this->actingAsStaff($this->hr)->get(route('hr.hiring.applications.show', $application))->assertOk()->assertSee('Stage history')->assertSee('Schedule an interview');
    }

    public function test_the_standard_letter_is_the_full_one_and_a_full_letter_can_be_issued(): void
    {
        $this->assertGreaterThan(4000, str_word_count(OfferLetterTemplate::TEXT));
        app(SettingsStore::class)->set(Offers::SETTING_TEMPLATES, ['default' => OfferLetterTemplate::SHORT], $this->hr);

        $requisition = HrRequisition::factory()->approved()->create(['company_id' => $this->company->id, 'grade_id' => $this->grade->id]);
        $candidate = HrCandidate::factory()->create(['name' => 'Clara Candidate']);
        $application = HrApplication::factory()->create(['requisition_id' => $requisition->id, 'candidate_id' => $candidate->id, 'stage' => 'offer']);
        $offer = HrOffer::query()->create([
            'application_id' => $application->id, 'company_id' => $this->company->id, 'grade_id' => $this->grade->id, 'designation' => 'Sales executive',
            'start_on' => '2027-03-01', 'probation_months' => 6, 'notice_months' => 2, 'currency' => 'EUR', 'basic' => '3000.00', 'housing' => '500.00',
            'transport' => '0.00', 'other' => '0.00', 'range_check' => 'none', 'status' => HrOffer::APPROVED, 'prepared_by' => $this->hr->id,
        ]);

        $letter = app(Offers::class)->draftLetter($offer->fresh());
        $this->assertStringContainsString('as Sales executive. Everyone who met you', $letter);
        $this->assertStringContainsString('Your total monthly salary will be EUR 3,500.00', $letter);
        $this->assertDoesNotMatchRegularExpression('/\{[a-z_]+\}/', $letter);

        $issued = preg_replace('/\[[^\]]*\]/', 'as agreed', $letter);
        $this->actingAsStaff($this->hr)->put(route('hr.hiring.offers.update', $offer), ['action' => 'send', 'body' => $issued])->assertSessionHas('hr_status');
        $this->assertSame(trim($issued), $offer->fresh()->letter_body);
        $this->actingAsStaff($this->hr)->get(route('hr.hiring.offers.download', $offer))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    private function acceptedOffer(HrApplication $application): HrOffer
    {
        return HrOffer::query()->create([
            'application_id' => $application->id, 'company_id' => $this->company->id, 'grade_id' => $this->grade->id, 'designation' => 'Sales executive',
            'start_on' => '2027-03-01', 'probation_months' => 6, 'notice_months' => 2, 'currency' => 'EUR', 'basic' => '3000.00', 'housing' => '500.00',
            'transport' => '0.00', 'other' => '0.00', 'range_check' => 'none', 'status' => HrOffer::ACCEPTED, 'prepared_by' => $this->hr->id,
            'letter_body' => 'Welcome.', 'sent_at' => now(), 'answered_at' => now(),
        ]);
    }
}
