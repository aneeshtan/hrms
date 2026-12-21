<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\DocumentKind;
use App\Hr\DocumentKinds;
use App\Models\EmployeeDocument;
use App\Models\EmployeeProfile;
use App\Models\HrAccessGrant;
use App\Models\HrCompany;
use App\Models\HrDocumentKind;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/** The daily HR warnings go to the HR people who look after each person, and kinds of document are kept per country. */
class AlertsScopeTest extends TestCase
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
        $this->inGulf = $this->staffIn($this->gulf, 'Gus Gulf', probationEnds: '2027-04-20', leftOn: '2027-04-10');
        $this->inOman = $this->staffIn($this->oman, 'Ola Oman', probationEnds: '2027-04-21');
    }

    private function staffIn(HrCompany $company, string $name, Role $role = Role::Employee, ?string $probationEnds = null, ?string $leftOn = null): User
    {
        $user = User::factory()->role($role)->create(['name' => $name]);
        EmployeeProfile::query()->create(['user_id' => $user->id, 'company_id' => $company->id, 'probation_ends_on' => $probationEnds, 'left_on' => $leftOn]);

        return $user;
    }

    /** @return list<string> */
    private function titles(User $user): array
    {
        return $user->notifications()->get()->pluck('data.title')->sort()->values()->all();
    }

    public function test_each_warning_goes_to_the_hr_people_who_look_after_the_person(): void
    {
        EmployeeDocument::factory()->create(['user_id' => $this->inGulf->id, 'kind' => DocumentKind::Visa, 'expires_on' => '2027-05-01']);
        EmployeeDocument::factory()->create(['user_id' => $this->inOman->id, 'kind' => DocumentKind::Passport, 'expires_on' => '2027-05-02']);

        $this->artisan('hr:alerts')->expectsOutput('5 HR warnings raised.')->assertSuccessful();

        $this->assertSame([
            'Gus Gulf: last working day was 10 Apr 2027',
            'Gus Gulf: probation ends on 20 Apr 2027',
            'Gus Gulf: visa / work permit expires on 1 May 2027',
        ], $this->titles($this->aeHr));
        $this->assertSame([
            'Ola Oman: passport expires on 2 May 2027',
            'Ola Oman: probation ends on 21 Apr 2027',
        ], $this->titles($this->omHr));

        // Group HR looks after everyone, so hears about both.
        $this->assertCount(5, $this->titles($this->groupHr));
        $this->assertSame(['Your visa / work permit expires on 1 May 2027'], $this->titles($this->inGulf));
    }

    public function test_a_kind_with_fewer_alert_days_skips_the_earlier_warnings(): void
    {
        HrDocumentKind::query()->where('code', 'passport')->whereNull('country')->update(['alert_days' => 30]);
        $passport = EmployeeDocument::factory()->create(['user_id' => $this->inOman->id, 'kind' => DocumentKind::Passport, 'expires_on' => '2027-06-01']);
        EmployeeProfile::query()->update(['probation_ends_on' => null, 'left_on' => null]);

        $this->artisan('hr:alerts')->expectsOutput('0 HR warnings raised.');
        $this->assertNull($passport->fresh()->alert_stage);

        $this->travelTo(CarbonImmutable::parse('2027-05-10 06:00:00', 'UTC'));
        $this->artisan('hr:alerts')->expectsOutput('1 HR warning raised.');
        $this->assertSame('30', $passport->fresh()->alert_stage);
    }

    public function test_the_existing_kinds_are_there_for_everywhere_and_a_country_adds_its_own(): void
    {
        $kinds = app(DocumentKinds::class);
        $this->assertSame(array_map(fn (DocumentKind $kind): string => $kind->value, DocumentKind::cases()), $kinds->forCountry(null)->pluck('code')->all());
        $this->assertSame('Visa / work permit', $kinds->label(DocumentKind::Visa));

        $this->actingAsStaff($this->aeHr)->post(route('hr.setup.document-kinds.store'), ['label' => 'Resident card', 'country' => 'OM', 'alert_days' => 45])->assertForbidden();
        $this->actingAsStaff($this->aeHr)->post(route('hr.setup.document-kinds.store'), ['label' => 'Resident card', 'alert_days' => 45])->assertForbidden();
        $this->actingAsStaff($this->omHr)->post(route('hr.setup.document-kinds.store'), ['label' => 'Resident card', 'country' => 'om', 'alert_days' => 45])
            ->assertSessionHas('hr_status', 'Resident card is added.');

        $card = HrDocumentKind::query()->where('code', 'resident_card')->sole();
        $this->assertSame(['OM', 45], [$card->country, $card->alert_days]);
        $kinds = app(DocumentKinds::class);
        $this->assertContains('resident_card', $kinds->forPerson($this->inOman)->pluck('code')->all());
        $this->assertNotContains('resident_card', $kinds->forPerson($this->inGulf)->pluck('code')->all());

        // Only group HR changes a kind for everywhere; another country's HR cannot touch Oman's.
        $passport = HrDocumentKind::query()->where('code', 'passport')->sole();
        $this->actingAsStaff($this->omHr)->put(route('hr.setup.document-kinds.update', $passport), ['label' => 'Passport', 'alert_days' => 90, 'is_active' => 1])->assertForbidden();
        $this->actingAsStaff($this->aeHr)->put(route('hr.setup.document-kinds.update', $card), ['label' => 'Card', 'alert_days' => 90, 'is_active' => 1])->assertForbidden();
        $this->actingAsStaff($this->groupHr)->put(route('hr.setup.document-kinds.update', $passport), ['label' => 'Passport', 'alert_days' => 90, 'is_active' => 1])->assertSessionHas('hr_status');
        $this->assertSame(90, $passport->fresh()->alert_days);
    }

    public function test_the_setup_guide_is_for_group_hr_and_country_hr_keeps_only_their_kinds_there(): void
    {
        $this->actingAsStaff($this->groupHr)->get(route('hr.setup.index'))->assertOk()
            ->assertSee('Do one step at a time')->assertSee('Kinds of document')->assertSee('Everywhere');

        $this->actingAsStaff($this->aeHr)->get(route('hr.setup.index'))->assertOk()
            ->assertDontSee('Do one step at a time')->assertSee('Kinds of document')->assertSee('The setup guide is for HR for the whole group.');
        $this->actingAsStaff($this->aeHr)->put(route('hr.setup.mark', 'grades'), ['state' => 'done'])->assertForbidden();
        $this->actingAsStaff($this->aeHr)->get(route('hr.setup.staff-list'))->assertForbidden();
    }
}
