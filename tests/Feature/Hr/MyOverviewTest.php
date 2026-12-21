<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\HrOverview;
use App\Models\EmployeeDocument;
use App\Models\EmployeeProfile;
use App\Models\HrAnnouncement;
use App\Models\HrAppraisal;
use App\Models\HrAppraisalCycle;
use App\Models\HrAttendanceDay;
use App\Models\HrCourse;
use App\Models\HrCourseEnrolment;
use App\Models\HrExpenseClaim;
use App\Models\HrPolicy;
use App\Models\HrPolicyVersion;
use App\Models\HrRequest;
use App\Models\HrThanks;
use App\Models\LeaveRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class MyOverviewTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $person;

    private User $colleague;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-16 06:00:00', 'UTC'));
        $this->person = User::factory()->role(Role::Employee)->create(['name' => 'Pat Person']);
        $this->colleague = User::factory()->role(Role::Employee)->create(['name' => 'Cleo Colleague']);
        EmployeeProfile::factory()->create(['user_id' => $this->person->id, 'scanner_user_id' => '220', 'joined_on' => '2024-01-01', 'emergency_contact' => 'Sam, sibling']);
    }

    public function test_everything_that_waits_for_the_person_is_in_one_list_most_urgent_first(): void
    {
        $this->fillFor($this->person);

        $page = $this->actingAsStaff($this->person)->get(route('hr.index'))->assertOk();
        $titles = array_column($page->viewData('overview')['todo'], 'title');

        $this->assertEqualsCanonicalizing([
            'Explain a day of attendance',
            'Finish the course Data protection',
            'Read and sign a policy',
            'Set your goals for 2026',
            'Reply about Payslip question',
            'Finish your expense claim Dental visit',
            'Renew your passport',
        ], $titles);
        $tones = array_column($page->viewData('overview')['todo'], 'tone');
        $order = ['red' => 0, 'amber' => 1, 'gray' => 2];
        $ranks = array_map(fn (string $tone): int => $order[$tone], $tones);
        $sorted = $ranks;
        sort($sorted);
        $this->assertSame($sorted, $ranks);
        $this->assertSame(7, app(HrOverview::class)->waitingCount($this->person), 'The menu badge says the same number.');
        $page->assertSee('For you to do (7)')->assertSee('Was due 10 Dec 2026');
    }

    public function test_the_figures_are_the_persons_own(): void
    {
        $this->fillFor($this->person);

        $figures = $this->figures($this->person);
        $this->assertSame('1', $figures['Attendance in December']['value']);
        $this->assertContains('1 absent, not explained', array_column($figures['Attendance in December']['notes'], 'text'));
        $this->assertSame(['0', 'of 1 finished'], [$figures['Courses']['value'], $figures['Courses']['unit']]);
        $this->assertSame('1', $figures['Requests to HR and IT']['value']);
        $this->assertSame('0', $figures['Expense claims']['value'], 'A draft is not being checked by anyone.');

        // A colleague sees nothing of it.
        $page = $this->actingAsStaff($this->colleague)->get(route('hr.index'))->assertOk()
            ->assertDontSee('Dental visit')->assertDontSee('Payslip question')->assertDontSee('Data protection')->assertDontSee('Brilliant handover');
        $this->assertSame(['Read and sign a policy'], array_column($page->viewData('overview')['todo'], 'title'));
        $page->assertSee('Your emergency contact is missing');
        $this->assertSame('—', $this->figures($this->colleague)['Attendance in December']['value'], 'Without a scanner ID nothing is counted.');
    }

    public function test_good_to_know_shows_news_thanks_and_who_is_away_without_the_kind_of_leave(): void
    {
        $this->fillFor($this->person);
        LeaveRequest::factory()->create(['user_id' => $this->colleague->id, 'type' => 'sick', 'status' => 'approved', 'starts_on' => '2026-12-15', 'ends_on' => '2026-12-17', 'days' => 3]);

        $page = $this->actingAsStaff($this->person)->get(route('hr.index'))->assertOk()
            ->assertSee('New office hours')->assertSee('Thanks from Cleo Colleague')->assertSee('Brilliant handover');
        $this->assertSame(['Cleo Colleague'], $page->viewData('overview')['news']['awayToday']);
        $this->assertStringNotContainsString('Sick', str($page->getContent())->betweenFirst('id="good-to-know"', '</section>')->toString());
    }

    public function test_nothing_waiting_says_so_and_the_menu_badge_counts_policies(): void
    {
        $this->actingAsStaff($this->person)->get(route('hr.index'))->assertOk()->assertSee('Nothing is waiting for you.');
        $this->assertSame(0, app(HrOverview::class)->waitingCount($this->person));

        $this->policy();
        $this->assertSame(1, app(HrOverview::class)->waitingCount($this->person));
    }

    /** @return array<string, array<string, mixed>> */
    private function figures(User $person): array
    {
        return array_column($this->actingAsStaff($person)->get(route('hr.index'))->viewData('overview')['figures'], null, 'label');
    }

    private function policy(): void
    {
        $policy = HrPolicy::factory()->create(['title' => 'Code of conduct', 'requires_signature' => true]);
        $version = HrPolicyVersion::factory()->create(['hr_policy_id' => $policy->id]);
        $policy->forceFill(['current_version_id' => $version->id])->save();
    }

    private function fillFor(User $person): void
    {
        $this->policy();
        $day = ['user_id' => $person->id, 'scanner_user_id' => '220'];
        HrAttendanceDay::factory()->create([...$day, 'work_date' => '2026-12-14']);
        HrAttendanceDay::factory()->absent()->create([...$day, 'work_date' => '2026-12-15']);
        $course = HrCourse::factory()->create(['title' => 'Data protection', 'status' => HrCourse::PUBLISHED]);
        HrCourseEnrolment::factory()->create(['hr_course_id' => $course->id, 'user_id' => $person->id, 'due_on' => '2026-12-10', 'started_at' => now()->subDays(9)]);
        $cycle = HrAppraisalCycle::factory()->create(['year' => 2026, 'status' => HrAppraisalCycle::GOAL_SETTING, 'goal_setting_to' => '2026-12-20']);
        HrAppraisal::factory()->create(['cycle_id' => $cycle->id, 'user_id' => $person->id]);
        HrRequest::factory()->create(['user_id' => $person->id, 'subject' => 'Payslip question', 'status' => HrRequest::WAITING]);
        HrExpenseClaim::factory()->create(['user_id' => $person->id, 'title' => 'Dental visit']);
        EmployeeDocument::factory()->create(['user_id' => $person->id, 'kind' => 'passport', 'expires_on' => '2027-02-01']);
        HrAnnouncement::query()->create(['title' => 'New office hours', 'body' => 'From 4 January we open at 8:30.', 'author_id' => $this->colleague->id]);
        HrThanks::factory()->create(['from_user_id' => $this->colleague->id, 'to_user_id' => $person->id, 'message' => 'Brilliant handover']);
    }
}
