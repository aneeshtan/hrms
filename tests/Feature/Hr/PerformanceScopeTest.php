<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Branding\Branding;
use App\Hr\Performance\PerformanceAccess;
use App\Hr\Performance\RatingImport;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrAppraisal;
use App\Models\HrAppraisalCycle;
use App\Models\HrCompany;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Performance for a group of companies: cycles per company or country, and HR, viewers and notices kept to their people. */
class PerformanceScopeTest extends TestCase
{
    use LazilyRefreshDatabase;

    private HrCompany $gulf;

    private HrCompany $gulfBranch;

    private HrCompany $oman;

    private User $groupHr;

    private User $gulfHr;

    private User $omanHr;

    private User $viewer;

    private User $inGulf;

    private User $inBranch;

    private User $inOman;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-03-10 06:00:00', 'UTC'));

        $this->gulf = HrCompany::factory()->create(['name' => 'SAMPLE Gulf', 'country' => 'AE']);
        $this->gulfBranch = HrCompany::factory()->branchOf($this->gulf)->create(['name' => 'SAMPLE Gulf Abu Dhabi']);
        $this->oman = HrCompany::factory()->create(['name' => 'SAMPLE Oman', 'country' => 'OM']);

        $this->groupHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Gina Group']);
        $this->gulfHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Aisha Gulf']);
        HrAccessGrant::factory()->holder($this->gulfHr)->country('AE')->create();
        $this->omanHr = User::factory()->role(Role::Employee)->create(['name' => 'Omar Oman']);
        HrAccessGrant::factory()->holder($this->omanHr)->company($this->oman)->create();
        $this->viewer = User::factory()->role(Role::Manager)->create(['name' => 'Vera Viewer']);
        HrAccessGrant::factory()->holder($this->viewer)->country('AE')->viewer()->create();

        $this->inGulf = $this->staffIn($this->gulf, 'Gulf Person');
        $this->inBranch = $this->staffIn($this->gulfBranch, 'Branch Person');
        $this->inOman = $this->staffIn($this->oman, 'Oman Person');
    }

    public function test_two_companies_run_their_own_cycle_in_the_same_year_and_nobody_is_in_two(): void
    {
        $this->actingAsStaff($this->gulfHr)->post(route('hr.performance.cycles.store'), ['year' => 2027, 'audience' => 'country:AE'])->assertSessionHas('hr_status');
        $this->actingAsStaff($this->omanHr)->post(route('hr.performance.cycles.store'), ['year' => 2027, 'audience' => 'company:'.$this->oman->id])->assertSessionHas('hr_status');
        $this->assertSame(2, HrAppraisalCycle::query()->where('year', 2027)->count());

        // A cycle for the whole group, or a second one over the same people, is refused.
        $this->actingAsStaff($this->groupHr)->post(route('hr.performance.cycles.store'), ['year' => 2027, 'audience' => 'group'])->assertSessionHas('hr_error');
        $this->actingAsStaff($this->gulfHr)->post(route('hr.performance.cycles.store'), ['year' => 2027, 'audience' => 'company:'.$this->gulf->id])->assertSessionHas('hr_error');
        // Scoped HR set up cycles only for what they look after.
        $this->actingAsStaff($this->gulfHr)->post(route('hr.performance.cycles.store'), ['year' => 2028, 'audience' => 'group'])->assertSessionHas('hr_error');
        $this->actingAsStaff($this->omanHr)->post(route('hr.performance.cycles.store'), ['year' => 2028, 'audience' => 'country:AE'])->assertSessionHas('hr_error');
        $this->assertSame(2, HrAppraisalCycle::query()->count());

        $gulfCycle = HrAppraisalCycle::query()->where('country', 'AE')->sole();
        $omanCycle = HrAppraisalCycle::query()->where('company_id', $this->oman->id)->sole();

        $this->actingAsStaff($this->omanHr)->put(route('hr.performance.cycles.advance', $gulfCycle))->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->put(route('hr.performance.cycles.advance', $gulfCycle))->assertSessionHas('hr_status');
        $this->actingAsStaff($this->omanHr)->put(route('hr.performance.cycles.advance', $omanCycle))->assertSessionHas('hr_status');

        $this->assertEqualsCanonicalizing([$this->inGulf->id, $this->inBranch->id], $gulfCycle->appraisals()->pluck('user_id')->all());
        $this->assertSame([$this->inOman->id], $omanCycle->appraisals()->pluck('user_id')->all());

        // Each person sees their own cycle as theirs.
        $this->actingAsStaff($this->inOman)->get(route('hr.performance.index'))->assertOk()->assertSee($omanCycle->name);
    }

    public function test_group_hr_still_runs_one_cycle_for_everyone(): void
    {
        $this->actingAsStaff($this->groupHr)->post(route('hr.performance.cycles.store'), ['year' => 2027])->assertSessionHas('hr_status');
        $cycle = HrAppraisalCycle::query()->sole();
        $this->assertNull($cycle->company_id);
        $this->assertNull($cycle->country);

        $this->actingAsStaff($this->groupHr)->put(route('hr.performance.cycles.advance', $cycle))->assertSessionHas('hr_status');
        $this->assertTrue($cycle->appraisals()->where('user_id', $this->inOman->id)->exists());
        $this->assertTrue($cycle->appraisals()->where('user_id', $this->groupHr->id)->exists());

        // Country HR may not move a cycle that covers people they do not look after.
        $this->actingAsStaff($this->gulfHr)->put(route('hr.performance.cycles.advance', $cycle))->assertForbidden();
    }

    public function test_country_hr_reaches_only_the_appraisals_of_their_people(): void
    {
        $cycle = HrAppraisalCycle::factory()->phase(HrAppraisalCycle::CALIBRATION)->create(['year' => 2027]);
        $gulf = $this->atHrLevel($cycle, $this->inGulf, 3.0);
        $oman = $this->atHrLevel($cycle, $this->inOman, 3.0);

        $this->actingAsStaff($this->gulfHr)->get(route('hr.performance.show', $gulf))->assertOk();
        $this->actingAsStaff($this->gulfHr)->get(route('hr.performance.show', $oman))->assertForbidden();
        $this->actingAsStaff($this->groupHr)->get(route('hr.performance.show', $oman))->assertOk();

        $this->actingAsStaff($this->gulfHr)->get(route('hr.performance.index'))->assertOk()
            ->assertSee('Gulf Person')->assertDontSee('Oman Person');
        $this->actingAsStaff($this->groupHr)->get(route('hr.performance.index'))->assertOk()
            ->assertSee('Gulf Person')->assertSee('Oman Person');

        $this->actingAsStaff($this->gulfHr)->post(route('hr.performance.calibrate', $oman), ['rating' => ''])->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->put(route('hr.performance.close-without-rating', $oman), ['reason' => 'Left'])->assertForbidden();
        $this->actingAsStaff($this->gulfHr)->post(route('hr.performance.calibrate', $gulf), ['rating' => ''])->assertSessionHas('hr_status');
        $this->assertSame('done', $gulf->fresh()->calibration_level);
        $this->assertSame('hr', $oman->fresh()->calibration_level);
    }

    public function test_the_hr_calibration_step_and_its_notices_go_to_the_persons_own_hr(): void
    {
        $cycle = HrAppraisalCycle::factory()->phase(HrAppraisalCycle::CALIBRATION)->create(['year' => 2027]);
        $oman = $this->atHrLevel($cycle, $this->inOman, 3.0);

        $names = app(PerformanceAccess::class)->calibrators($oman)->pluck('name')->sort()->values()->all();
        $this->assertSame(['Gina Group', 'Omar Oman'], $names);
    }

    public function test_a_viewer_reads_where_their_people_stand_and_never_an_appraisal(): void
    {
        $cycle = HrAppraisalCycle::factory()->phase(HrAppraisalCycle::CLOSED)->create(['year' => 2026, 'cut_off_on' => '2026-10-01']);
        $gulf = HrAppraisal::factory()->create(['cycle_id' => $cycle->id, 'user_id' => $this->inGulf->id, 'goals_status' => HrAppraisal::GOALS_APPROVED, 'final_rating' => 3.7]);
        HrAppraisal::factory()->create(['cycle_id' => $cycle->id, 'user_id' => $this->inOman->id, 'final_rating' => 2.1]);

        $this->actingAsStaff($this->viewer)->get(route('hr.performance.index'))->assertOk()
            ->assertSee('Gulf Person')->assertSee('3.7')
            ->assertDontSee('Oman Person')
            ->assertDontSee(route('hr.performance.show', $gulf))
            ->assertDontSee('Set up a cycle');
        $this->actingAsStaff($this->viewer)->get(route('hr.performance.show', $gulf))->assertForbidden();
        $this->actingAsStaff($this->viewer)->post(route('hr.performance.cycles.store'), ['year' => 2028])->assertForbidden();
    }

    public function test_a_ratings_file_row_about_someone_outside_the_hr_persons_reach_is_refused(): void
    {
        $rows = [
            ['row' => 2, 'cells' => ['email' => $this->inGulf->email, 'year' => '2025', 'rating' => '3.5']],
            ['row' => 3, 'cells' => ['email' => $this->inOman->email, 'year' => '2025', 'rating' => '3.5']],
        ];

        $checked = app(RatingImport::class)->check($rows, $this->gulfHr);

        $this->assertSame([$this->inGulf->id], array_column($checked['ratings'], 'user_id'));
        $this->assertSame([['row' => 3, 'column' => 'email', 'problem' => 'No '.app(Branding::class)->productName().' account with this email']], $checked['errors']);
        $this->assertSame(2, count(app(RatingImport::class)->check($rows, $this->groupHr)['ratings']));
    }

    public function test_the_page_asks_the_database_the_same_few_times_for_20_or_200_ratings_in_calibration(): void
    {
        $cycle = HrAppraisalCycle::factory()->phase(HrAppraisalCycle::CALIBRATION)->create(['year' => 2027]);
        $this->manyAtHrLevel($cycle, 20);
        $few = $this->queriesFor($this->groupHr);

        $this->manyAtHrLevel($cycle, 180);
        $many = $this->queriesFor($this->groupHr);

        $this->actingAsStaff($this->groupHr)->get(route('hr.performance.index'))->assertSee('Ratings waiting for your calibration (200)');
        $this->assertLessThanOrEqual($few + 3, $many, 'Queries grew with the number of appraisals: '.$few.' for 20, '.$many.' for 200.');
        $this->assertLessThan(80, $many);
    }

    private function queriesFor(User $user): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAsStaff($user)->get(route('hr.performance.index'))->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    private function manyAtHrLevel(HrAppraisalCycle $cycle, int $count): void
    {
        $manager = User::factory()->role(Role::Employee)->create();
        EmployeeProfile::query()->create(['user_id' => $manager->id, 'company_id' => $this->gulf->id]);

        for ($i = 0; $i < $count; $i++) {
            $person = User::factory()->role(Role::Employee)->reportsTo($manager)->create();
            EmployeeProfile::query()->create(['user_id' => $person->id, 'company_id' => $i % 2 === 0 ? $this->gulf->id : $this->oman->id]);
            $this->atHrLevel($cycle, $person, 3.0);
        }
    }

    private function atHrLevel(HrAppraisalCycle $cycle, User $person, float $rating): HrAppraisal
    {
        return HrAppraisal::factory()->create([
            'cycle_id' => $cycle->id,
            'user_id' => $person->id,
            'goals_status' => HrAppraisal::GOALS_APPROVED,
            'self_submitted_at' => now(),
            'manager_submitted_at' => now(),
            'overall_rating' => $rating,
            'calibrated_rating' => $rating,
            'potential' => 'medium',
            'calibration_level' => 'hr',
        ]);
    }

    private function staffIn(HrCompany $company, string $name): User
    {
        $user = User::factory()->role(Role::Employee)->create(['name' => $name]);
        EmployeeProfile::query()->create(['user_id' => $user->id, 'company_id' => $company->id, 'joined_on' => '2025-01-01']);

        return $user;
    }
}
