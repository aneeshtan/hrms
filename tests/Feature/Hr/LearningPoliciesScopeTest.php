<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Policies\PolicyLibrary;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrCompany;
use App\Models\HrCourse;
use App\Models\HrPolicy;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * Courses and policies made for a company or country are kept by the HR covering it; a group policy is kept by group
 * HR, while HR of part of the group follows who has signed it among its own people.
 */
class LearningPoliciesScopeTest extends TestCase
{
    use LazilyRefreshDatabase;

    private HrCompany $gulf;

    private HrCompany $oman;

    private User $groupHr;

    private User $aeHr;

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
        $this->inGulf = $this->staffIn($this->gulf, 'Gus Gulf');
        $this->inOman = $this->staffIn($this->oman, 'Ola Oman');
    }

    private function staffIn(HrCompany $company, string $name, Role $role = Role::Employee): User
    {
        $user = User::factory()->role($role)->create(['name' => $name]);
        EmployeeProfile::query()->create(['user_id' => $user->id, 'company_id' => $company->id]);

        return $user;
    }

    public function test_country_hr_makes_courses_only_for_its_own_part_and_cannot_touch_another(): void
    {
        $details = ['title' => 'Gulf safety', 'summary' => 'About it', 'estimated_minutes' => 15, 'pass_mark' => 80, 'mandatory' => 0, 'day_one' => 0, 'any_order' => 0];

        $this->actingAsStaff($this->aeHr)->post(route('hr.learning.courses.store'), $details)
            ->assertSessionHas('hr_error', fn (string $message): bool => str_contains($message, 'Choose a company or country you look after'));
        $this->assertSame(0, HrCourse::query()->count());

        $this->actingAsStaff($this->aeHr)->post(route('hr.learning.courses.store'), $details + ['company_id' => $this->oman->id])
            ->assertSessionHas('hr_error');
        $this->actingAsStaff($this->aeHr)->post(route('hr.learning.courses.store'), $details + ['company_id' => $this->gulf->id])
            ->assertSessionMissing('hr_error');
        $this->assertSame($this->gulf->id, HrCourse::query()->sole()->company_id);

        $omanCourse = HrCourse::factory()->create(['title' => 'Muscat induction', 'company_id' => $this->oman->id]);
        $groupCourse = HrCourse::factory()->create(['title' => 'Group code of conduct']);

        $this->actingAsStaff($this->aeHr)->get(route('hr.learning.index'))->assertOk()
            ->assertSee('Gulf safety')->assertDontSee('Muscat induction');
        $this->actingAsStaff($this->aeHr)->get(route('hr.learning.courses.edit', $omanCourse))->assertForbidden();
        $this->actingAsStaff($this->aeHr)->put(route('hr.learning.courses.status', $omanCourse), ['status' => 'archived'])->assertForbidden();
        $this->actingAsStaff($this->aeHr)->get(route('hr.learning.courses.edit', $groupCourse))->assertForbidden();
        $this->assertSame(HrCourse::PUBLISHED, $omanCourse->fresh()->status);

        $this->actingAsStaff($this->groupHr)->get(route('hr.learning.courses.edit', $omanCourse))->assertOk();
    }

    public function test_country_hr_keeps_its_own_policies_and_follows_group_signing_only_for_its_people(): void
    {
        $pdf = fn (): UploadedFile => UploadedFile::fake()->createWithContent('policy.pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n");
        $fields = fn (array $extra): array => $extra + ['title' => 'Gulf travel', 'category' => 'policy', 'version_label' => '1.0', 'effective_on' => '2027-01-01', 'requires_signature' => 1, 'pdf' => $pdf()];

        $this->actingAsStaff($this->aeHr)->post(route('hr.policies.store'), $fields([]))
            ->assertSessionHas('hr_error', fn (string $message): bool => str_contains($message, 'only HR for the whole group adds a policy for everyone'));
        $this->actingAsStaff($this->aeHr)->post(route('hr.policies.store'), $fields(['country_code' => 'OM']))->assertSessionHas('hr_error');
        $this->actingAsStaff($this->aeHr)->post(route('hr.policies.store'), $fields(['country_code' => 'AE']))->assertSessionHas('hr_status');
        $gulfPolicy = HrPolicy::query()->where('title', 'Gulf travel')->sole();

        $omanPolicy = HrPolicy::factory()->create(['title' => 'Oman dress code', 'country_code' => 'OM']);
        $groupPolicy = HrPolicy::factory()->create(['title' => 'Group conduct']);
        app(PolicyLibrary::class)->sign($groupPolicy->fresh(), $this->inGulf, '127.0.0.1');

        $index = $this->actingAsStaff($this->aeHr)->get(route('hr.policies.index'))->assertOk();
        $index->assertSee('Gulf travel')->assertSee('Group conduct')->assertDontSee('Oman dress code');
        // Of the group policy, Aisha counts only the two people of the Gulf company: herself and Gus, who signed.
        $index->assertSee('1 of 2 signed');

        $this->actingAsStaff($this->aeHr)->get(route('hr.policies.people', $groupPolicy))->assertOk()
            ->assertSee('Gus Gulf')->assertDontSee('Ola Oman');
        $this->actingAsStaff($this->groupHr)->get(route('hr.policies.people', $groupPolicy))->assertOk()
            ->assertSee('Gus Gulf')->assertSee('Ola Oman')->assertSee('1 of 4 signed');

        $this->actingAsStaff($this->aeHr)->get(route('hr.policies.people', $omanPolicy))->assertForbidden();
        $this->actingAsStaff($this->aeHr)->put(route('hr.policies.update', $groupPolicy), ['title' => 'Mine now', 'category' => 'policy'])->assertForbidden();
        $this->actingAsStaff($this->aeHr)->put(route('hr.policies.archive', $omanPolicy))->assertForbidden();
        $this->actingAsStaff($this->aeHr)->put(route('hr.policies.archive', $gulfPolicy), ['archived' => 1])->assertSessionHas('hr_status');
        $this->assertSame('Group conduct', $groupPolicy->fresh()->title);
        $this->assertNotNull($gulfPolicy->fresh()->archived_at);
    }

    public function test_reminders_reach_only_the_people_the_hr_person_looks_after(): void
    {
        $groupPolicy = HrPolicy::factory()->create(['title' => 'Group conduct']);

        $this->actingAsStaff($this->aeHr)->post(route('hr.policies.remind', $groupPolicy))->assertSessionHas('hr_status');

        $this->assertSame(1, $this->inGulf->notifications()->count());
        $this->assertSame(0, $this->inOman->notifications()->count());

        $this->actingAsStaff($this->groupHr)->post(route('hr.policies.campaign'))->assertSessionHas('hr_status');
        $this->assertSame(1, $this->inOman->notifications()->count());
    }

    public function test_the_signing_drill_down_is_a_page_at_a_time(): void
    {
        foreach (range(1, 55) as $n) {
            $this->staffIn($this->gulf, sprintf('Person %02d', $n));
        }
        $policy = HrPolicy::factory()->create(['title' => 'Group conduct', 'country_code' => 'AE']);

        $first = $this->actingAsStaff($this->aeHr)->get(route('hr.policies.people', $policy))->assertOk();
        $first->assertSee('0 of 57 signed')->assertSee('Page 1 of 2')->assertSee('Person 01')->assertDontSee('Person 55');

        $this->actingAsStaff($this->aeHr)->get(route('hr.policies.people', ['policy' => $policy, 'page' => 2]))->assertOk()
            ->assertSee('Person 55')->assertDontSee('Person 01');
    }
}
