<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\ChecklistKind;
use App\Hr\Checklists;
use App\Models\EmployeeProfile;
use App\Models\EmployeeTask;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * Onboarding and exit on the HR Centre page: checklists started from a template with an owner per step, the buddy,
 * the facts of an exit and the warning once a last working day has passed.
 */
class OnboardingAndExitTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $manager;

    private User $joiner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-02-02 06:00:00', 'UTC'));

        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->manager = User::factory()->role(Role::Manager)->create(['name' => 'Mona Manager']);
        $this->joiner = User::factory()->role(Role::Employee)->reportsTo($this->manager)->create(['name' => 'Nabil New']);
        EmployeeProfile::factory()->create(['user_id' => $this->joiner->id, 'joined_on' => '2027-02-01']);
    }

    public function test_hr_starts_onboarding_from_the_template_and_each_owner_is_told_once(): void
    {
        $this->actingAsStaff($this->manager)->post(route('hr.checklists.start', [$this->joiner, 'onboarding']))->assertForbidden();
        $this->actingAsStaff($this->hr)->post(route('hr.checklists.start', [$this->joiner, 'sideways']))->assertNotFound();

        $this->actingAsStaff($this->hr)->post(route('hr.checklists.start', [$this->joiner, 'onboarding']))
            ->assertRedirect(route('hr.index', ['person' => $this->joiner->id]).'#person-'.$this->joiner->id)->assertSessionHas('hr_status');

        $tasks = EmployeeTask::query()->where('user_id', $this->joiner->id)->get();
        $this->assertCount(count(Checklists::DEFAULTS['onboarding']), $tasks);
        $this->assertSame('2027-02-15', $tasks->first()->due_on->toDateString());
        $this->assertSame(2, $tasks->where('assignee_id', $this->manager->id)->count());
        $this->assertSame(2, $tasks->where('assignee_id', $this->joiner->id)->count());
        $this->assertSame('Day-1 plan and introductions', $tasks->firstWhere('assignee_id', $this->manager->id)->title);

        $bell = $this->manager->unreadNotifications()->sole();
        $this->assertSame(HrNotice::TASK_ASSIGNED, $bell->data['kind']);
        $this->assertSame('Onboarding of Nabil New', $bell->data['title']);
        $this->assertSame('2 steps for you, due by 15 Feb 2027.', $bell->data['body']);
        $this->assertSame('Your onboarding checklist', $this->joiner->unreadNotifications()->sole()->data['title']);

        // A second start is refused rather than doubling the list.
        $this->actingAsStaff($this->hr)->post(route('hr.checklists.start', [$this->joiner, 'onboarding']))->assertSessionHas('hr_error');
        $this->assertSame($tasks->count(), EmployeeTask::query()->count());
    }

    public function test_the_owner_or_hr_ticks_a_step_and_hr_hands_steps_to_others(): void
    {
        $it = User::factory()->role(Role::Employee)->create(['name' => 'Idris IT']);
        $hrStep = EmployeeTask::factory()->create(['user_id' => $this->joiner->id, 'title' => 'Laptop ready']);
        $ownStep = EmployeeTask::factory()->create(['user_id' => $this->joiner->id, 'title' => 'Sign policies', 'assignee_id' => $this->joiner->id]);

        $tick = fn (User $user, EmployeeTask $task, array $data = ['action' => 'done']) => $this->actingAsStaff($user)->put(route('hr.tasks.update', $task), $data);

        $tick($this->joiner, $hrStep)->assertSessionHas('hr_error');
        $tick($it, $ownStep)->assertSessionHas('hr_error');
        $tick($this->joiner, $hrStep, ['action' => 'assign', 'assignee_id' => $this->joiner->id])->assertForbidden();
        $this->assertNull($hrStep->fresh()->done_at);

        $tick($this->joiner, $ownStep)->assertRedirect(route('hr.index').'#tasks')->assertSessionHas('hr_status', 'Done: Sign policies');
        $this->assertSame($this->joiner->id, $ownStep->fresh()->done_by);

        $tick($this->hr, $hrStep, ['action' => 'assign', 'assignee_id' => $it->id])->assertSessionHas('hr_status');
        $this->assertSame($it->id, $hrStep->fresh()->assignee_id);
        $this->assertSame('Laptop ready', $it->unreadNotifications()->sole()->data['body']);

        $this->actingAsStaff($it)->get(route('hr.index'))->assertOk()
            ->assertSee('My onboarding and exit steps (1)')->assertSee('Laptop ready')->assertSee('Nabil New')->assertDontSee('Sign policies');
        $tick($it, $hrStep)->assertSessionHas('hr_status');
        $this->assertNotNull($hrStep->fresh()->done_at);
        $this->actingAsStaff($it)->get(route('hr.index'))->assertDontSee('My onboarding and exit steps');

        $tick($this->hr, $hrStep, ['action' => 'reopen'])->assertSessionHas('hr_status', 'Reopened: Laptop ready');
        $this->assertNull($hrStep->fresh()->done_at);

        $this->actingAsStaff($this->hr)->post(route('hr.tasks.store', $this->joiner), ['kind' => 'onboarding', 'title' => 'Port pass'])->assertSessionHas('hr_status');
        $added = EmployeeTask::query()->where('title', 'Port pass')->sole();
        $this->assertNull($added->assignee_id);
        $this->actingAsStaff($this->joiner)->delete(route('hr.tasks.destroy', $added))->assertForbidden();
        $this->actingAsStaff($this->hr)->delete(route('hr.tasks.destroy', $added))->assertSessionHas('hr_status');
        $this->assertSame(2, EmployeeTask::query()->count());
    }

    public function test_hr_edits_the_templates_and_names_a_buddy(): void
    {
        $this->actingAsStaff($this->manager)->put(route('hr.checklists.templates'), ['onboarding' => 'x'])->assertForbidden();
        $this->actingAsStaff($this->hr)->put(route('hr.checklists.templates'), [
            'onboarding' => "Desk and chair\n\n  Manager:  Welcome lunch \nEmployee: Photo for the business card",
            'offboarding' => 'Keys returned',
        ])->assertSessionHas('hr_status');

        $this->assertSame(['Desk and chair', 'Manager:  Welcome lunch', 'Employee: Photo for the business card'], app(Checklists::class)->templates()['onboarding']);
        app(Checklists::class)->start($this->joiner, ChecklistKind::Onboarding, $this->hr);
        $this->assertSame(
            [['Desk and chair', null], ['Welcome lunch', $this->manager->id], ['Photo for the business card', $this->joiner->id]],
            EmployeeTask::query()->orderBy('sort_order')->get()->map(fn (EmployeeTask $t): array => [$t->title, $t->assignee_id])->all(),
        );

        $save = fn (array $file) => $this->actingAsStaff($this->hr)->put(route('hr.people.update', $this->joiner), $file);
        $save(['buddy_id' => $this->joiner->id])->assertSessionHasErrors('buddy_id');
        $save(['buddy_id' => $this->manager->id])->assertSessionHas('hr_status');

        $this->assertSame($this->manager->id, $this->joiner->employeeProfile->fresh()->buddy_id);
        $this->assertContains("You are Nabil New's buddy", $this->manager->unreadNotifications()->get()->pluck('data.title')->all());
        $this->actingAsStaff($this->joiner->fresh())->get(route('hr.index'))->assertSee('Your buddy is')->assertSee('Mona Manager');
        $this->actingAsStaff($this->hr)->get(route('hr.index', ['person' => $this->joiner->id]))->assertOk()->assertSee('Onboarding checklist')->assertSee('0 of 3 done')->assertSee('Welcome lunch');
    }

    public function test_an_exit_is_recorded_gets_its_checklist_and_hr_is_warned_once_the_last_day_passes(): void
    {
        $this->actingAsStaff($this->hr)->put(route('hr.people.update', $this->joiner), [
            'exit_type' => 'resignation', 'resigned_on' => '2027-02-01', 'left_on' => '2027-02-26', 'exit_reason' => 'Relocating', 'rehire_eligible' => '1',
        ])->assertSessionHas('hr_status');

        $profile = $this->joiner->employeeProfile->fresh();
        $this->assertSame('resignation', $profile->exit_type);
        $this->assertSame('2027-02-01', $profile->resigned_on->toDateString());
        $this->assertTrue($profile->rehire_eligible);

        $this->actingAsStaff($this->hr)->post(route('hr.checklists.start', [$this->joiner, 'offboarding']))->assertSessionHas('hr_status');
        $exit = EmployeeTask::query()->where('kind', 'offboarding')->get();
        $this->assertCount(count(Checklists::DEFAULTS['offboarding']), $exit);
        $this->assertSame('2027-02-26', $exit->first()->due_on->toDateString());
        $this->assertSame(2, $exit->where('assignee_id', $this->manager->id)->count());

        // On the last working day itself nothing is raised; the day after, HR is told once.
        $this->travelTo(CarbonImmutable::parse('2027-02-26 06:00:00', 'UTC'));
        $this->artisan('hr:alerts')->expectsOutput('0 HR warnings raised.');
        $this->travelTo(CarbonImmutable::parse('2027-02-27 06:00:00', 'UTC'));
        $this->artisan('hr:alerts')->expectsOutput('1 HR warning raised.');
        $this->artisan('hr:alerts')->expectsOutput('0 HR warnings raised.');

        $bell = $this->hr->unreadNotifications()->get()->firstWhere('data.kind', HrNotice::EXIT_DUE);
        $this->assertSame('Nabil New: last working day was 26 Feb 2027', $bell->data['title']);
        $this->assertTrue($this->joiner->fresh()->is_active);

        $this->actingAsStaff($this->hr)->get(route('hr.index'))->assertOk()
            ->assertSee('Last working day was 26 Feb 2027 and the account is still active')
            ->assertSee('Exit checklist: 9 steps open, was due 26 Feb 2027');

        // Once the account is disabled the person drops off the list and nothing more is raised.
        $this->joiner->update(['is_active' => false]);
        $this->actingAsStaff($this->hr)->get(route('hr.index'))->assertDontSee('Last working day was 26 Feb 2027');
    }
}
