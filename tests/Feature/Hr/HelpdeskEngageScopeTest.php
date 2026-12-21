<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\DocumentUpload\BulkDocuments;
use App\Hr\Helpdesk\RequestDesk;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrAwardNomination;
use App\Models\HrAwardWindow;
use App\Models\HrCompany;
use App\Models\HrLetter;
use App\Models\HrRequest;
use App\Models\HrSuggestion;
use App\Models\HrSurvey;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * Requests, surveys, recognition, letters and scans stay with the HR people who look after the person they are about;
 * what is the whole group's is kept by group HR.
 */
class HelpdeskEngageScopeTest extends TestCase
{
    use LazilyRefreshDatabase;

    private HrCompany $gulf;

    private HrCompany $oman;

    private User $groupHr;

    private User $aeHr;

    private User $omHr;

    private User $inGulf;

    private User $inOman;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2027-04-14 06:00:00', 'UTC'));

        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE']);
        $this->oman = HrCompany::factory()->create(['name' => 'SAMPLE Oman', 'country' => 'OM']);
        $this->groupHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Gina Group']);
        $this->aeHr = $this->staffIn($this->gulf, 'Aisha AE HR', Role::HumanResources);
        HrAccessGrant::factory()->holder($this->aeHr)->country('AE')->create();
        $this->omHr = $this->staffIn($this->oman, 'Omar OM HR', Role::HumanResources);
        HrAccessGrant::factory()->holder($this->omHr)->country('OM')->create();
        $this->inGulf = $this->staffIn($this->gulf, 'Gus Gulf', email: 'gus.gulf@example.com');
        $this->inOman = $this->staffIn($this->oman, 'Ola Oman', email: 'ola.oman@example.com');
    }

    private function staffIn(HrCompany $company, string $name, Role $role = Role::Employee, ?string $email = null): User
    {
        $user = User::factory()->role($role)->create(['name' => $name] + ($email ? ['email' => $email] : []));
        EmployeeProfile::query()->create(['user_id' => $user->id, 'company_id' => $company->id]);

        return $user;
    }

    public function test_a_request_for_hr_reaches_only_the_hr_people_who_look_after_the_person(): void
    {
        $request = app(RequestDesk::class)->raise($this->inOman, ['category' => 'payroll_question', 'subject' => 'Payslip for March', 'details' => 'Please send it.']);

        $this->assertSame(1, $this->omHr->notifications()->count());
        $this->assertSame(1, $this->groupHr->notifications()->count());
        $this->assertSame(0, $this->aeHr->notifications()->count());

        $this->actingAsStaff($this->omHr)->get(route('hr.requests.show', $request))->assertOk();
        $this->actingAsStaff($this->aeHr)->get(route('hr.requests.show', $request))->assertForbidden();
        $this->actingAsStaff($this->aeHr)->get(route('hr.requests.index'))->assertOk()->assertDontSee('Payslip for March');
        $this->actingAsStaff($this->omHr)->get(route('hr.requests.index'))->assertOk()->assertSee('Payslip for March');

        $confidential = HrRequest::factory()->create(['user_id' => $this->inGulf->id, 'confidential' => true, 'subject' => 'A private matter']);
        $this->actingAsStaff($this->aeHr)->get(route('hr.requests.show', $confidential))->assertOk();
        $this->actingAsStaff($this->omHr)->get(route('hr.requests.show', $confidential))->assertForbidden();
        $this->actingAsStaff($this->omHr)->get(route('hr.requests.index'))->assertDontSee('A private matter');
    }

    public function test_late_requests_are_escalated_to_the_persons_own_hr_and_the_queue_is_paged(): void
    {
        HrRequest::factory()->create(['user_id' => $this->inGulf->id, 'subject' => 'Late one', 'first_response_due_at' => now()->subHour()]);

        app(RequestDesk::class)->escalate();
        $this->assertSame(1, $this->aeHr->notifications()->count());
        $this->assertSame(0, $this->omHr->notifications()->count());

        HrRequest::factory()->count(55)->create(['user_id' => $this->inGulf->id]);
        $this->actingAsStaff($this->aeHr)->get(route('hr.requests.index'))->assertOk()
            ->assertSee('Requests to handle (56)')->assertSee('Page 1 of 2');
        $this->actingAsStaff($this->aeHr)->get(route('hr.requests.index', ['late' => 1]))->assertOk()
            ->assertSee('Requests to handle (1)')->assertSee('Late one');
    }

    public function test_only_group_hr_keeps_the_request_categories_awards_suggestions_and_announcements(): void
    {
        $categories = ['categories' => [['key' => 'payroll_question', 'label' => 'Payroll question', 'handler' => 'hr', 'response_hours' => 8, 'resolution_days' => 3]]];
        $this->actingAsStaff($this->aeHr)->put(route('hr.requests.categories'), $categories)->assertForbidden();
        $this->actingAsStaff($this->aeHr)->put(route('hr.recognition.values'), ['values' => "Care\nCraft"])->assertForbidden();
        $this->actingAsStaff($this->aeHr)->post(route('hr.recognition.windows.store'), ['name' => 'Spark', 'opens_on' => '2027-05-01', 'closes_on' => '2027-05-31'])->assertForbidden();
        $this->actingAsStaff($this->aeHr)->post(route('hr.recognition.announcements.store'), ['title' => 'Hello', 'body' => 'Everyone'])->assertForbidden();
        $this->actingAsStaff($this->aeHr)->post(route('hr.surveys.defaults'))->assertForbidden();

        $suggestion = HrSuggestion::query()->create(['body' => 'More plants in the office', 'status' => 'new', 'posted_on' => '2027-04-10']);
        $this->actingAsStaff($this->aeHr)->put(route('hr.suggestions.update', $suggestion), ['status' => 'done'])->assertForbidden();
        $this->actingAsStaff($this->aeHr)->get(route('hr.surveys.index'))->assertOk()->assertDontSee('More plants in the office');
        $this->actingAsStaff($this->groupHr)->get(route('hr.surveys.index'))->assertOk()->assertSee('More plants in the office');

        $this->actingAsStaff($this->groupHr)->put(route('hr.recognition.values'), ['values' => "Care\nCraft"])->assertSessionHas('hr_status');
    }

    public function test_surveys_and_nominations_stay_with_the_hr_who_keep_them(): void
    {
        $omanSurvey = HrSurvey::factory()->create(['title' => 'Muscat pulse', 'country_code' => 'OM']);
        $gulfSurvey = HrSurvey::factory()->create(['title' => 'Dubai pulse', 'company_id' => $this->gulf->id]);

        $this->actingAsStaff($this->aeHr)->get(route('hr.surveys.index'))->assertSee('Dubai pulse')->assertDontSee('Muscat pulse');
        $this->actingAsStaff($this->aeHr)->get(route('hr.surveys.results', $omanSurvey))->assertForbidden();
        $this->actingAsStaff($this->aeHr)->get(route('hr.surveys.results', $gulfSurvey))->assertOk();

        // Sending to "all" reaches only the people of the survey's own company.
        $this->actingAsStaff($this->aeHr)->post(route('hr.surveys.send', $gulfSurvey), ['audience' => 'all', 'closes_on' => '2027-04-30'])->assertSessionHas('hr_status');
        $this->assertSame(0, $this->inOman->notifications()->count());
        $this->assertSame(1, $this->inGulf->notifications()->count());

        $this->actingAsStaff($this->aeHr)->post(route('hr.surveys.store'), [
            'title' => 'Muscat again', 'kind' => 'pulse', 'country_code' => 'OM',
            'questions' => [['label' => 'How are you?', 'type' => 'rating']],
        ])->assertSessionHas('hr_error');
        $this->assertSame(2, HrSurvey::query()->count());

        $window = HrAwardWindow::factory()->create();
        $nomination = HrAwardNomination::factory()->create(['window_id' => $window->id, 'nominee_id' => $this->inOman->id, 'nominator_id' => $this->inGulf->id, 'reason' => 'Always cheerful in Muscat']);
        $this->actingAsStaff($this->aeHr)->get(route('hr.recognition.index'))->assertOk()->assertDontSee('Always cheerful in Muscat');
        $this->actingAsStaff($this->aeHr)->put(route('hr.recognition.nominations.update', $nomination), ['decision' => 'validated'])->assertForbidden();
        $this->actingAsStaff($this->omHr)->get(route('hr.recognition.index'))->assertOk()->assertSee('Always cheerful in Muscat');
    }

    public function test_letters_and_scans_stay_inside_the_people_the_hr_person_looks_after(): void
    {
        $this->actingAsStaff($this->aeHr)->post(route('hr.letters.store'), ['type' => 'salary_certificate', 'member' => $this->inOman->id])->assertForbidden();
        $this->assertSame(0, HrLetter::query()->count());

        $this->actingAsStaff($this->inOman)->post(route('hr.letters.store'), ['type' => 'employment'])->assertSessionHas('hr_status');
        $letter = HrLetter::query()->sole();
        $this->assertSame(1, $this->omHr->notifications()->count());
        $this->assertSame(0, $this->aeHr->notifications()->count());

        $this->actingAsStaff($this->aeHr)->put(route('hr.letters.update', $letter), ['action' => 'issue', 'body' => 'Ola works here.'])->assertSessionHas('hr_error');
        $this->assertSame(HrLetter::REQUESTED, $letter->fresh()->status);

        // A scan named for someone outside the HR person's people is not matched to them.
        $this->actingAsStaff($this->aeHr)->get(route('hr.document-upload.index'))->assertOk()
            ->assertViewHas('people', fn ($people): bool => $people->pluck('name')->sort()->values()->all() === ['Aisha AE HR', 'Gus Gulf']);
        $people = (new \ReflectionMethod(BulkDocuments::class, 'people'))->invoke(app(BulkDocuments::class), $this->aeHr);
        $this->assertSame([$this->inGulf->id], $people['emails']['gus.gulf'] ?? null);
        $this->assertArrayNotHasKey('ola.oman', $people['emails']);
    }
}
