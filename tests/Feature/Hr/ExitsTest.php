<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Exits\ExitRules;
use App\Hr\Exits\SettlementCalculator;
use App\Hr\Exits\Settlements;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use App\Models\EmployeeTask;
use App\Models\HrCompany;
use App\Models\HrGrade;
use App\Models\HrSeparation;
use App\Models\HrSettlement;
use App\Models\User;
use App\Notifications\HrNotice;
use App\Settings\SettingsStore;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Resignation, termination, final settlement, exit interview and access removal. */
class ExitsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $secondHr;

    private User $admin;

    private User $manager;

    private User $person;

    private User $other;

    private HrCompany $company;

    private HrGrade $grade;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-02-02 06:00:00', 'UTC'));
        Storage::fake(config('hr.documents.disk'));

        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->secondHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Huda HR']);
        $this->admin = User::factory()->role(Role::Administrator)->create(['name' => 'Adam Admin']);
        $this->manager = User::factory()->role(Role::Employee)->create(['name' => 'Mona Manager']);
        $this->person = User::factory()->role(Role::Employee)->reportsTo($this->manager)->create(['name' => 'Sami Staff']);
        $this->other = User::factory()->role(Role::Employee)->create(['name' => 'Omar Other']);

        $this->company = HrCompany::factory()->create(['name' => 'SAMPLE Dubai', 'country' => 'AE', 'currency' => 'AED']);
        $this->grade = HrGrade::factory()->create(['code' => 'H', 'notice_months' => 3]);
        EmployeeProfile::factory()->create([
            'user_id' => $this->person->id,
            'joined_on' => '2024-03-03',
            'company_id' => $this->company->id,
            'grade_id' => $this->grade->id,
            'annual_leave_days' => 10,
        ]);
        EmployeePay::factory()->create(['user_id' => $this->person->id, 'currency' => 'AED']);
    }

    public function test_the_notice_period_comes_from_the_grade_unless_the_company_has_an_override(): void
    {
        $this->actingAsStaff($this->person)->get(route('hr.exits.index'))->assertOk()
            ->assertSee('My resignation')
            ->assertSee('3 months')
            ->assertSee('2 May 2027')
            ->assertDontSee('Final settlement rules by country')
            ->assertDontSee('Start a termination');

        // Someone with no grade gives one month.
        $this->actingAsStaff($this->other)->get(route('hr.exits.index'))->assertOk()->assertSee('1 month')->assertSee('2 Mar 2027');

        $save = fn (User $user) => $this->actingAsStaff($user)->put(route('hr.exits.notice'), ['overrides' => [
            ['company_id' => $this->company->id, 'grade' => 'h', 'months' => 2],
            ['company_id' => '', 'grade' => '', 'months' => ''],
        ]]);
        $save($this->person)->assertForbidden();
        $save($this->hr)->assertSessionHas('hr_status');
        $this->assertSame([$this->company->id => ['H' => 2]], app(SettingsStore::class)->get(ExitRules::SETTING_NOTICE));

        $this->actingAsStaff($this->person)->get(route('hr.exits.index'))->assertSee('2 months')->assertSee('2 Apr 2027');

        $this->resign($this->person)->assertSessionHas('hr_status');
        $separation = HrSeparation::query()->sole();
        $this->assertSame(2, $separation->notice_months);
        $this->assertSame('2027-04-02', $separation->earliest_last_day->toDateString());
    }

    public function test_a_resignation_goes_from_the_person_to_the_manager_to_hr_and_onto_the_employee_file(): void
    {
        $this->resign($this->person, ['requested_last_day' => '2027-02-01'])->assertSessionHasErrors('requested_last_day');
        $this->resign($this->person, ['reason_category' => 'nonsense'])->assertSessionHasErrors('reason_category');
        $this->resign($this->person)->assertRedirect(route('hr.exits.index').'#my-resignation')->assertSessionHas('hr_status');
        $this->resign($this->person)->assertSessionHas('hr_error');

        $separation = HrSeparation::query()->sole();
        $this->assertSame(HrSeparation::SUBMITTED, $separation->status);
        $this->assertSame('2027-02-02', $separation->submitted_on->toDateString());
        $this->assertSame('2027-05-02', $separation->earliest_last_day->toDateString());
        $this->assertStringNotContainsString('new city', (string) DB::table('hr_separations')->value('reason'));
        $this->assertSame(HrNotice::RESIGNATION_SUBMITTED, $this->manager->unreadNotifications()->sole()->data['kind']);
        $this->assertSame('Sami Staff has resigned', $this->hr->unreadNotifications()->sole()->data['title']);

        // Nobody else sees or touches it; the manager sees it and acknowledges.
        $this->actingAsStaff($this->other)->get(route('hr.exits.index'))->assertOk()->assertDontSee('Sami Staff');
        $this->actingAsStaff($this->other)->get(route('hr.exits.show', $separation))->assertForbidden();
        $this->actingAsStaff($this->other)->post(route('hr.exits.withdraw', $separation))->assertForbidden();
        $this->actingAsStaff($this->other)->post(route('hr.exits.acknowledge', $separation))->assertForbidden();
        $this->actingAsStaff($this->person)->post(route('hr.exits.acknowledge', $separation))->assertForbidden();
        $this->actingAsStaff($this->manager)->get(route('hr.exits.show', $separation))->assertForbidden();

        $accept = fn (User $user, array $data) => $this->actingAsStaff($user)->put(route('hr.exits.accept', $separation), $data);
        $accept($this->hr, ['last_working_day' => '2027-05-02'])->assertSessionHas('hr_error', fn (string $message): bool => str_contains($message, 'Mona Manager'));

        $this->actingAsStaff($this->manager)->get(route('hr.exits.index'))->assertOk()->assertSee('My team\'s resignations (1)', false)->assertSee('Sami Staff');
        $this->actingAsStaff($this->manager)->post(route('hr.exits.acknowledge', $separation), ['comment' => 'Hand-over planned.'])->assertSessionHas('hr_status');
        $this->assertSame(HrSeparation::ACKNOWLEDGED, $separation->fresh()->status);
        $this->assertSame($this->manager->id, $separation->fresh()->acknowledged_by);

        // HR accepts: staff cannot, and a day inside the notice period needs the notice waived or shortened with a reason.
        $accept($this->person, ['last_working_day' => '2027-05-02'])->assertForbidden();
        $accept($this->manager, ['last_working_day' => '2027-05-02'])->assertForbidden();
        $accept($this->hr, ['last_working_day' => '2027-03-31'])->assertSessionHas('hr_error');
        $accept($this->hr, ['last_working_day' => '2027-03-31', 'notice_change' => 'shortened'])->assertSessionHas('hr_error');
        $this->assertNull($this->person->employeeProfile()->first()->left_on);

        $this->actingAsStaff($this->hr)->get(route('hr.exits.show', $separation))->assertOk()
            ->assertSee('Resignation of Sami Staff')->assertSee('Accept the resignation')->assertSee('Hand-over planned.')->assertSee('moving to a new city');

        $accept($this->hr, [
            'last_working_day' => '2027-03-31', 'notice_change' => 'shortened', 'notice_change_reason' => 'Successor already in place',
            'notice_pay_days' => 5, 'notice_pay_direction' => 'deduct',
        ])->assertSessionHas('hr_status');

        $separation->refresh();
        $this->assertSame(HrSeparation::ACCEPTED, $separation->status);
        $this->assertSame('shortened', $separation->notice_change);
        $this->assertSame(-5, $separation->notice_pay_days);
        $this->assertSame($this->hr->id, $separation->decided_by);

        $profile = $this->person->employeeProfile()->first();
        $this->assertSame('2027-03-31', $profile->left_on->toDateString());
        $this->assertSame('2027-02-02', $profile->resigned_on->toDateString());
        $this->assertSame('resignation', $profile->exit_type);
        $this->assertSame('Relocation', $profile->exit_reason);

        // The exit checklist is started, with the visa steps of a UAE company added once.
        $titles = EmployeeTask::query()->where('user_id', $this->person->id)->where('kind', 'offboarding')->pluck('title');
        $this->assertTrue($titles->contains('Hand-over of work agreed'));
        $this->assertSame(1, $titles->filter(fn (string $title): bool => $title === 'Cancel labour card')->count());
        $this->assertSame(1, $titles->filter(fn (string $title): bool => $title === 'Cancel residence visa')->count());
        $this->actingAsStaff($this->hr)->post(route('hr.exits.checklist', $separation))->assertSessionHas('hr_status');
        $this->assertSame($titles->count(), EmployeeTask::query()->where('user_id', $this->person->id)->where('kind', 'offboarding')->count());

        $decided = $this->person->unreadNotifications()->get()->firstWhere('data.kind', HrNotice::RESIGNATION_DECIDED);
        $this->assertSame('Your resignation is accepted', $decided->data['title']);
        $this->assertTrue(AuditLog::query()->where('action', 'hr_resignation_accepted')->where('entity_id', (string) $separation->id)->exists());

        // After HR has accepted, the person can no longer withdraw; only HR cancels, which clears the file again.
        $this->actingAsStaff($this->person)->post(route('hr.exits.withdraw', $separation))->assertSessionHas('hr_error');
        $this->actingAsStaff($this->person)->get(route('hr.exits.index'))->assertOk()->assertSee('Accepted')->assertSee('31 Mar 2027')->assertDontSee('Submit a resignation');
        $this->actingAsStaff($this->person)->post(route('hr.exits.cancel', $separation), ['reason' => 'I changed my mind'])->assertForbidden();
        $this->actingAsStaff($this->hr)->post(route('hr.exits.cancel', $separation))->assertSessionHasErrors('reason');
        $this->actingAsStaff($this->hr)->post(route('hr.exits.cancel', $separation), ['reason' => 'Agreed to stay'])->assertSessionHas('hr_status');

        $this->assertSame(HrSeparation::CANCELLED, $separation->fresh()->status);
        $profile->refresh();
        $this->assertNull($profile->left_on);
        $this->assertNull($profile->exit_type);
        $this->assertNull($profile->resigned_on);
    }

    public function test_a_person_withdraws_before_hr_accepts_and_hr_never_handles_their_own_resignation(): void
    {
        $this->resign($this->person);
        $separation = HrSeparation::query()->sole();

        $this->actingAsStaff($this->person)->post(route('hr.exits.withdraw', $separation))->assertSessionHas('hr_status');
        $this->assertSame(HrSeparation::WITHDRAWN, $separation->fresh()->status);
        $this->actingAsStaff($this->hr)->put(route('hr.exits.accept', $separation), ['last_working_day' => '2027-05-02'])->assertSessionHas('hr_error');

        // Having withdrawn, they can resign again later.
        $this->resign($this->person)->assertSessionHas('hr_status');

        // Someone in HR resigns: they cannot open, acknowledge or accept their own; a colleague does.
        $this->resign($this->hr);
        $own = HrSeparation::query()->where('user_id', $this->hr->id)->sole();
        $this->actingAsStaff($this->hr)->get(route('hr.exits.show', $own))->assertForbidden();
        $this->actingAsStaff($this->hr)->post(route('hr.exits.acknowledge', $own))->assertForbidden();
        $this->actingAsStaff($this->hr)->put(route('hr.exits.accept', $own), ['last_working_day' => '2027-03-02'])->assertSessionHas('hr_error');
        $this->actingAsStaff($this->hr)->get(route('hr.exits.index'))->assertOk()->assertSee('Exits in progress (1)');
        $this->actingAsStaff($this->secondHr)->put(route('hr.exits.accept', $own), ['last_working_day' => '2027-03-02'])->assertSessionHas('hr_status');
        $this->assertSame(HrSeparation::ACCEPTED, $own->fresh()->status);
    }

    public function test_only_hr_prepares_a_termination_with_evidence_and_the_person_is_never_told_or_shown_it(): void
    {
        $data = fn (array $with = []): array => $with + [
            'member' => $this->person->id, 'kind' => 'termination', 'reason' => 'Repeated no-shows after two warnings.',
            'evidence_note' => 'Two signed warning letters.', 'last_working_day' => '2027-02-28',
            'evidence' => [UploadedFile::fake()->createWithContent('warning.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF")],
        ];
        $prepare = fn (User $user, array $input) => $this->actingAsStaff($user)->post(route('hr.exits.terminate'), $input);

        $prepare($this->manager, $data())->assertForbidden();
        $prepare($this->hr, $data(['evidence' => []]))->assertSessionHasErrors('evidence');
        $prepare($this->hr, $data(['evidence_note' => '']))->assertSessionHasErrors('evidence_note');
        $prepare($this->hr, $data(['kind' => 'resignation']))->assertSessionHasErrors('kind');
        $prepare($this->hr, $data(['evidence' => [UploadedFile::fake()->create('note.exe', 10, 'application/x-msdownload')]]))->assertSessionHasErrors('evidence.0');
        $this->assertSame(0, HrSeparation::query()->count());

        $prepare($this->hr, $data())->assertSessionHas('hr_status');
        $separation = HrSeparation::query()->sole();
        $this->assertSame(HrSeparation::PREPARING, $separation->status);
        $this->assertSame($this->hr->id, $separation->created_by);
        $this->assertStringNotContainsString('no-shows', (string) DB::table('hr_separations')->value('reason'));
        $this->assertStringNotContainsString('warning letters', (string) DB::table('hr_separations')->value('evidence_note'));

        $file = Document::query()->sole();
        $this->assertSame('hr_separation', $file->category);
        $this->assertTrue($file->documentable->is($separation));
        $this->actingAsStaff($this->secondHr)->get(route('documents.view', $file))->assertOk();
        $this->actingAsStaff($this->person)->get(route('documents.view', $file))->assertForbidden();
        $this->actingAsStaff($this->manager)->get(route('documents.download', $file))->assertForbidden();

        // A second one for the same person is refused.
        $prepare($this->secondHr, $data())->assertSessionHas('hr_error');

        // The person and their manager hear and see nothing, and the person can still resign without a hint.
        $this->assertSame(0, $this->person->notifications()->count());
        $this->assertSame(0, $this->manager->notifications()->count());
        $this->actingAsStaff($this->person)->get(route('hr.exits.index'))->assertOk()
            ->assertSee('My resignation')->assertSee('Submit a resignation')
            ->assertDontSee('Termination')->assertDontSee('28 Feb 2027')->assertDontSee('Waiting for approval');
        $this->actingAsStaff($this->person)->get(route('hr.exits.show', $separation))->assertForbidden();
        $this->actingAsStaff($this->manager)->get(route('hr.exits.index'))->assertOk()->assertDontSee('Sami Staff');

        // The preparer cannot approve; nor can the person's own manager, even holding Manage HR; staff cannot at all.
        $approve = fn (User $user) => $this->actingAsStaff($user)->put(route('hr.exits.approve', $separation));
        $approve($this->hr)->assertSessionHas('hr_error', fn (string $message): bool => str_contains($message, 'You prepared this'));
        $approve($this->person)->assertForbidden();
        $approve($this->manager)->assertForbidden();
        $this->manager->forceFill(['role' => Role::HumanResources])->save();
        $approve($this->manager->fresh())->assertSessionHas('hr_error');
        $this->assertSame(HrSeparation::PREPARING, $separation->fresh()->status);
        $this->assertNull($this->person->employeeProfile()->first()->left_on);

        $this->actingAsStaff($this->hr)->get(route('hr.exits.show', $separation))->assertOk()
            ->assertSee('Termination of Sami Staff')->assertSee('Repeated no-shows')->assertSee('warning.pdf')->assertSee('Waiting for a second person');
        $this->actingAsStaff($this->admin)->get(route('hr.exits.show', $separation))->assertOk()->assertSee('Read the reason and open the evidence');

        $approve($this->admin)->assertSessionHas('hr_status');
        $separation->refresh();
        $this->assertSame(HrSeparation::ACCEPTED, $separation->status);
        $this->assertSame($this->admin->id, $separation->decided_by);

        $profile = $this->person->employeeProfile()->first();
        $this->assertSame('2027-02-28', $profile->left_on->toDateString());
        $this->assertSame('termination', $profile->exit_type);
        $this->assertSame('Termination', $profile->exit_reason);
        $this->assertNull($profile->resigned_on);

        // Still nothing to the person, no checklist until HR starts it, and their page shows no termination.
        $this->assertSame(0, $this->person->notifications()->count());
        $this->assertSame(0, EmployeeTask::query()->where('user_id', $this->person->id)->count());
        $this->actingAsStaff($this->person)->get(route('hr.exits.index'))->assertOk()->assertDontSee('Termination')->assertDontSee('28 Feb 2027')->assertSee('Submit a resignation');
        $this->assertSame(HrNotice::EXIT_APPROVAL, $this->hr->unreadNotifications()->sole()->data['kind']);

        $this->actingAsStaff($this->hr)->post(route('hr.exits.checklist', $separation))->assertSessionHas('hr_status');
        $this->assertTrue(EmployeeTask::query()->where('user_id', $this->person->id)->where('title', 'Cancel residence visa')->exists());
    }

    public function test_the_uae_rules_work_out_gratuity_and_leave_as_the_law_and_the_scope_state(): void
    {
        $calculator = new SettlementCalculator;
        [$country, $uae] = app(ExitRules::class)->for('ae');
        $this->assertSame('AE', $country);

        // Daily basic is 3,000 × 12 ÷ 365 = 98.6301.
        $three = $calculator->gratuity($uae, 3000, 4000, 3.0, false);
        $this->assertSame(63.0, $three['days']);
        $this->assertSame(98.6301, $three['rate']);
        $this->assertSame(6213.70, $three['amount']);
        $this->assertStringContainsString('3 years × 21 days = 63 days × 98.63 a day (basic pay × 12 ÷ 365)', $three['working']);

        // Seven years: 5 × 21 + 2 × 30 = 165 days.
        $seven = $calculator->gratuity($uae, 3000, 4000, 7.0, true);
        $this->assertSame(165.0, $seven['days']);
        $this->assertSame(16273.97, $seven['amount']);

        // Part of a year earns its share: 3.5 years is 73.5 days.
        $this->assertSame(7249.32, $calculator->gratuity($uae, 3000, 4000, 3.5, false)['amount']);

        // Under a year: nothing.
        $short = $calculator->gratuity($uae, 3000, 4000, 0.99, false);
        $this->assertSame(0.0, $short['amount']);
        $this->assertSame('Under 12 months of service: none.', $short['working']);

        // Thirty years would be 855 days (84,328.77): capped at 24 months of basic pay.
        $capped = $calculator->gratuity($uae, 3000, 4000, 30.0, false);
        $this->assertSame(72000.0, $capped['amount']);
        $this->assertStringContainsString('capped at 24 months of basic pay', $capped['working']);

        // Leave: gross × 12 ÷ 261 for each unused day.
        $leave = $calculator->leave($uae, 3000, 4000, 10);
        $this->assertSame(183.908, $leave['rate']);
        $this->assertSame(1839.08, $leave['amount']);
        $this->assertStringContainsString('gross pay × 12 ÷ 261', $leave['working']);

        // Any other country: leave on 365 days and no gratuity until HR enters a rule.
        [$country, $default] = app(ExitRules::class)->for('IN');
        $this->assertSame(ExitRules::DEFAULT_COUNTRY, $country);
        $this->assertSame(1315.07, $calculator->leave($default, 3000, 4000, 10)['amount']);
        $this->assertSame(0.0, $calculator->gratuity($default, 3000, 4000, 7.0, false)['amount']);

        // The switch that is left off: with it on, a resignation under three years keeps one third.
        $this->assertSame(1380.82, $calculator->gratuity(['resignation_reduces' => true] + $uae, 3000, 4000, 2.0, true)['amount']);
        $this->assertSame(4142.47, $calculator->gratuity(['resignation_reduces' => true] + $uae, 3000, 4000, 2.0, false)['amount']);

        // Notice: owed to the person, or not served.
        $this->assertSame(1315.07, $calculator->notice($uae, 4000, 10)['amount']);
        $this->assertSame(-657.53, $calculator->notice($uae, 4000, -5)['amount']);
        $this->assertNull($calculator->notice($uae, 4000, 0));

        // Service counts both the joining date and the last day.
        $this->assertSame(3.0, $calculator->serviceYears(CarbonImmutable::parse('2024-03-03'), CarbonImmutable::parse('2027-03-02')));
        $this->assertSame(0.0027, $calculator->serviceYears(CarbonImmutable::parse('2027-03-02'), CarbonImmutable::parse('2027-03-02')));
        // A leap year is 366 days long: a day short of the anniversary is not yet a full year.
        $this->assertSame(0.9973, $calculator->serviceYears(CarbonImmutable::parse('2024-01-02'), CarbonImmutable::parse('2024-12-31')));
        $this->assertSame(1.0, $calculator->serviceYears(CarbonImmutable::parse('2024-01-02'), CarbonImmutable::parse('2025-01-01')));
    }

    public function test_hr_edits_the_settlement_rules_of_a_country(): void
    {
        $rule = [
            'country' => 'om', 'leave_basis' => 'basic', 'leave_divisor' => 365, 'notice_divisor' => 365, 'gratuity_basis' => 'basic', 'gratuity_divisor' => 365,
            'gratuity_tiers' => [['up_to_years' => '', 'days_per_year' => 30], ['up_to_years' => '', 'days_per_year' => '']],
            'gratuity_min_months' => 12, 'gratuity_cap_months' => '', 'resignation_reduces' => 0,
        ];

        $this->actingAsStaff($this->person)->put(route('hr.exits.rules'), $rule)->assertForbidden();
        $this->actingAsStaff($this->hr)->put(route('hr.exits.rules'), ['country' => 'Oman'] + $rule)->assertSessionHasErrors('country');
        $this->actingAsStaff($this->hr)->put(route('hr.exits.rules'), $rule)->assertSessionHas('hr_status');

        [$country, $saved] = app(ExitRules::class)->for('OM');
        $this->assertSame('OM', $country);
        $this->assertSame('basic', $saved['leave_basis']);
        $this->assertSame([['up_to_years' => null, 'days_per_year' => 30.0]], $saved['gratuity_tiers']);
        $this->assertNull($saved['gratuity_cap_months']);
        $this->assertSame(261, app(ExitRules::class)->for('AE')[1]['leave_divisor']);

        $this->actingAsStaff($this->hr)->get(route('hr.exits.index'))->assertOk()
            ->assertSee('Final settlement rules by country')->assertSee('Other countries')->assertSee('Add a country')
            ->assertSee('Exit reasons, last 12 months')->assertSee('Access after the last working day')->assertSee('Start a termination or other exit')
            ->assertSee('Every figure is an estimate');
    }

    public function test_the_calculator_says_what_is_missing_instead_of_guessing(): void
    {
        $separation = HrSeparation::factory()->accepted('2027-03-02')->create(['user_id' => $this->other->id, 'decided_by' => $this->hr->id]);

        $this->actingAsStaff($this->hr)->get(route('hr.exits.show', $separation))->assertOk()
            ->assertSee('No joining date is on Omar Other\'s employee file')
            ->assertSee('No pay is recorded for Omar Other on 2 Mar 2027')
            ->assertDontSee('Calculate the settlement');
        $this->actingAsStaff($this->hr)->post(route('hr.exits.settlement.calculate', $separation))
            ->assertSessionHas('hr_error', fn (string $message): bool => str_contains($message, 'No joining date') && str_contains($message, 'No pay is recorded'));
        $this->assertSame(0, HrSettlement::query()->count());

        // Not before the last working day is agreed.
        $pending = HrSeparation::factory()->create(['user_id' => $this->person->id]);
        $this->actingAsStaff($this->hr)->post(route('hr.exits.settlement.calculate', $pending))
            ->assertSessionHas('hr_error', fn (string $message): bool => str_contains($message, 'The last working day is not agreed yet.'));
    }

    public function test_a_settlement_is_drafted_corrected_finalised_by_a_second_person_and_then_locked(): void
    {
        $separation = HrSeparation::factory()->accepted('2027-03-02')->create(['user_id' => $this->person->id, 'decided_by' => $this->hr->id, 'notice_pay_days' => -5]);
        $this->person->employeeProfile()->update(['left_on' => '2027-03-02']);

        $this->actingAsStaff($this->person)->post(route('hr.exits.settlement.calculate', $separation))->assertForbidden();
        $this->actingAsStaff($this->hr)->get(route('hr.exits.show', $separation))->assertOk()->assertSee('Calculate the settlement')->assertSee('the rules for AE');
        $this->actingAsStaff($this->hr)->post(route('hr.exits.settlement.calculate', $separation))->assertSessionHas('hr_status');

        // Three years of service on 3,000 basic and 4,000 gross, five days of notice not served. Ten days a year are earned
        // day by day: 61 days to 2 March give 1.67 days, not the whole year's ten.
        $settlement = HrSettlement::query()->sole();
        $this->assertSame('AE', $settlement->country);
        $this->assertSame('AED', $settlement->currency);
        $this->assertSame(3.0, $settlement->service_years);
        $this->assertSame(['leave' => 307.13, 'gratuity' => 6213.7, 'notice' => -657.53], array_column($settlement->lineItems(), 'amount', 'key'));
        $this->assertSame('6520.83', $settlement->total_earnings);
        $this->assertSame('657.53', $settlement->total_deductions);
        $this->assertSame('5863.30', $settlement->net);
        $this->assertSame($this->hr->id, $settlement->prepared_by);

        $raw = (array) DB::table('hr_settlements')->first();
        foreach (['basic', 'gross', 'lines', 'total_earnings', 'total_deductions', 'net'] as $column) {
            $this->assertNotSame($settlement->{$column}, $raw[$column]);
        }
        $this->assertStringNotContainsString('Unused annual leave', (string) $raw['lines']);
        $this->assertStringNotContainsString('7395', (string) json_encode(AuditLog::query()->where('action', 'hr_settlement_calculated')->sole()->toArray()));

        // HR corrects it line by line: eight days of leave, and two lines of their own.
        $update = fn (User $user, array $data) => $this->actingAsStaff($user)->put(route('hr.exits.settlement.update', $separation), $data);
        $update($this->person, [])->assertForbidden();
        $update($this->hr, [
            'lines' => ['leave' => ['days' => 8, 'amount' => '1839.08'], 'gratuity' => ['days' => 63, 'amount' => '6213.70'], 'notice' => ['days' => 5, 'amount' => '-657.53']],
            'others' => [
                ['label' => 'Air ticket home', 'amount' => 300, 'direction' => 'add'],
                ['label' => 'Laptop not returned', 'amount' => 500, 'direction' => 'deduct'],
                ['label' => '', 'amount' => '', 'direction' => 'add'],
            ],
        ])->assertSessionHas('hr_status');

        $settlement->refresh();
        $lines = $settlement->lineItems();
        $this->assertSame([1471.26, 6213.7, -657.53, 300.0, -500.0], array_map(fn (array $line): float => (float) $line['amount'], $lines));
        $this->assertStringContainsString('days corrected by HR', $lines[0]['working']);
        $this->assertSame('7984.96', $settlement->total_earnings);
        $this->assertSame('1157.53', $settlement->total_deductions);
        $this->assertSame('6827.43', $settlement->net);

        $this->actingAsStaff($this->hr)->get(route('hr.exits.show', $separation))->assertOk()
            ->assertSee('Estimate.')->assertSee(Settlements::ESTIMATE)->assertSee('AED 6,827.43')->assertSee('Air ticket home')
            ->assertSee('A second person in HR, or an administrator, finalises it')->assertDontSee('Finalise and lock');

        // The preparer cannot finalise, nor staff; no statement exists before it is final.
        $finalise = fn (User $user) => $this->actingAsStaff($user)->post(route('hr.exits.settlement.finalise', $separation));
        $finalise($this->hr)->assertSessionHas('hr_error', fn (string $message): bool => str_contains($message, 'second person'));
        $finalise($this->person)->assertForbidden();
        $this->actingAsStaff($this->hr)->get(route('hr.exits.settlement.download', $separation))->assertNotFound();
        $this->assertSame(HrSettlement::DRAFT, $settlement->fresh()->status);

        $this->actingAsStaff($this->secondHr)->get(route('hr.exits.show', $separation))->assertOk()->assertSee('Finalise and lock');
        $finalise($this->secondHr)->assertSessionHas('hr_status');

        $settlement->refresh();
        $this->assertTrue($settlement->isFinal());
        $this->assertSame($this->secondHr->id, $settlement->finalised_by);
        $this->assertSame('FS-2027-'.str_pad((string) $settlement->id, 4, '0', STR_PAD_LEFT), $settlement->reference);

        // Locked: no edit, no recalculation, no second finalising, and the separation can no longer be cancelled.
        $update($this->hr, ['others' => [['label' => 'Bonus', 'amount' => 9000, 'direction' => 'add']]])->assertSessionHas('hr_error', 'This settlement is finalised and can no longer be changed.');
        $this->actingAsStaff($this->secondHr)->post(route('hr.exits.settlement.calculate', $separation))->assertSessionHas('hr_error');
        $finalise($this->admin)->assertSessionHas('hr_error');
        $this->actingAsStaff($this->hr)->post(route('hr.exits.cancel', $separation), ['reason' => 'Mistake'])->assertSessionHas('hr_error');
        $this->assertSame('6827.43', $settlement->fresh()->net);

        $pdf = $this->actingAsStaff($this->hr)->get(route('hr.exits.settlement.download', $separation))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->actingAsStaff($this->person)->get(route('hr.exits.settlement.download', $separation))->assertForbidden();

        $html = view('hr.exits.statement', ['settlement' => $settlement->load('user.employeeProfile', 'preparer', 'finaliser'), 'separation' => $separation, 'lines' => $settlement->lineItems(), 'address' => 'Dubai'])->render();
        $this->assertStringContainsString('Final settlement statement', $html);
        $this->assertStringContainsString(Settlements::ESTIMATE, $html);
        $this->assertStringContainsString('AED 6,827.43', $html);
        $this->assertStringContainsString('Laptop not returned', $html);
        $this->assertStringContainsString('Huda HR', $html);

        $this->actingAsStaff($this->hr)->get(route('hr.exits.show', $separation))->assertOk()->assertSee('Download the statement (PDF)')->assertSee('It is locked.')->assertDontSee('Save draft');
    }

    public function test_hr_records_the_exit_interview_and_sees_the_reasons_people_left(): void
    {
        $separation = HrSeparation::factory()->accepted('2027-01-15')->create(['user_id' => $this->person->id, 'reason_category' => 'pay', 'decided_by' => $this->hr->id]);
        HrSeparation::factory()->accepted('2026-12-01')->create(['reason_category' => 'pay']);
        HrSeparation::factory()->termination()->create(['status' => HrSeparation::ACCEPTED, 'last_working_day' => '2026-06-30']);
        // Not counted: over a year ago, still to come, and withdrawn.
        HrSeparation::factory()->accepted('2026-01-31')->create(['reason_category' => 'health']);
        HrSeparation::factory()->accepted('2027-04-30')->create(['reason_category' => 'study']);
        HrSeparation::factory()->create(['status' => HrSeparation::WITHDRAWN, 'reason_category' => 'family', 'last_working_day' => '2027-01-10']);

        $data = ['interview_on' => '2027-01-14', 'interviewer_id' => $this->secondHr->id, 'interview_summary' => 'Left for a salary we could not match.', 'rehire_eligible' => 0];
        $this->actingAsStaff($this->person)->put(route('hr.exits.interview', $separation), $data)->assertForbidden();
        $this->actingAsStaff($this->manager)->put(route('hr.exits.interview', $separation), $data)->assertForbidden();
        $this->actingAsStaff($this->hr)->put(route('hr.exits.interview', $separation), ['interview_summary' => ''] + $data)->assertSessionHasErrors('interview_summary');
        $this->actingAsStaff($this->hr)->put(route('hr.exits.interview', $separation), $data)->assertSessionHas('hr_status');

        $separation->refresh();
        $this->assertSame('2027-01-14', $separation->interview_on->toDateString());
        $this->assertSame($this->secondHr->id, $separation->interviewer_id);
        $this->assertSame('Left for a salary we could not match.', $separation->interview_summary);
        $this->assertFalse($separation->rehire_eligible);
        $this->assertStringNotContainsString('salary', (string) DB::table('hr_separations')->where('id', $separation->id)->value('interview_summary'));
        $this->assertFalse($this->person->employeeProfile()->first()->rehire_eligible);

        $this->actingAsStaff($this->hr)->get(route('hr.exits.show', $separation))->assertOk()->assertSee('Held on 14 Jan 2027 by Huda HR')->assertSee('Not eligible');
        $this->actingAsStaff($this->hr)->get(route('hr.exits.index'))->assertOk()
            ->assertSeeInOrder(['Exit reasons, last 12 months', 'Pay and benefits', '2', '67%', 'Termination', '1', '33%']);
        $this->actingAsStaff($this->person)->get(route('hr.exits.index'))->assertOk()->assertDontSee('Exit reasons, last 12 months');
    }

    public function test_accounts_are_disabled_after_the_last_day_only_when_hr_turns_that_on(): void
    {
        $this->person->employeeProfile()->update(['left_on' => '2027-02-01']);
        EmployeeProfile::factory()->create(['user_id' => $this->other->id, 'left_on' => '2027-02-02']);
        EmployeeProfile::factory()->create(['user_id' => $this->admin->id, 'left_on' => '2027-01-01']);
        foreach ([[$this->person, '2027-02-01'], [$this->other, '2027-02-02'], [$this->admin, '2027-01-01']] as [$leaver, $lastDay]) {
            HrSeparation::factory()->accepted($lastDay)->create(['user_id' => $leaver->id, 'decided_by' => $this->hr->id]);
        }
        // A leaving date typed on a file, with no accepted exit behind it, never disables an account.
        $typedOnly = User::factory()->role(Role::Employee)->create(['name' => 'Tara Typed']);
        EmployeeProfile::factory()->create(['user_id' => $typedOnly->id, 'left_on' => '2027-01-15']);

        // Off by default: nothing changes.
        $this->artisan('hr:exits')->expectsOutput('0 accounts disabled.')->assertSuccessful();
        $this->assertTrue($this->person->fresh()->is_active);

        $this->actingAsStaff($this->person)->put(route('hr.exits.auto-disable'), ['on' => 1])->assertForbidden();
        $this->actingAsStaff($this->hr)->get(route('hr.exits.index'))->assertOk()->assertSee('Accounts are disabled by hand on the Staff accounts page')->assertSee('Turn on');
        $this->actingAsStaff($this->hr)->put(route('hr.exits.auto-disable'), ['on' => 1])->assertSessionHas('hr_status');
        $this->assertTrue(app(ExitRules::class)->autoDisable());

        // On: the day after the last working day. Someone whose last day is today keeps access, and so does an administrator.
        $this->artisan('hr:exits')->expectsOutput('1 account disabled.')->assertSuccessful();
        $this->assertFalse($this->person->fresh()->is_active);
        $this->assertTrue($this->other->fresh()->is_active);
        $this->assertTrue($this->admin->fresh()->is_active);
        $this->assertTrue($typedOnly->fresh()->is_active);

        $entry = AuditLog::query()->where('action', 'hr_exit_account_disabled')->sole();
        $this->assertSame((string) $this->person->id, $entry->entity_id);
        $this->assertNull($entry->user_id);
        $this->assertTrue(AuditLog::query()->where('action', 'team_member_disabled')->where('entity_id', (string) $this->person->id)->exists());

        $bell = $this->hr->unreadNotifications()->sole();
        $this->assertSame(HrNotice::EXIT_ACCOUNT_DISABLED, $bell->data['kind']);
        $this->assertSame('Sami Staff\'s account was disabled', $bell->data['title']);

        // A second run finds nothing more; turned off again, the next day changes nothing either.
        $this->artisan('hr:exits')->expectsOutput('0 accounts disabled.')->assertSuccessful();
        $this->actingAsStaff($this->hr)->put(route('hr.exits.auto-disable'), ['on' => 0])->assertSessionHas('hr_status');
        $this->travelTo(CarbonImmutable::parse('2027-02-03 06:00:00', 'UTC'));
        $this->artisan('hr:exits')->expectsOutput('0 accounts disabled.')->assertSuccessful();
        $this->assertTrue($this->other->fresh()->is_active);
    }

    /** @param  array<string, mixed>  $with */
    private function resign(User $user, array $with = []): TestResponse
    {
        return $this->actingAsStaff($user)->post(route('hr.exits.store'), $with + [
            'reason_category' => 'relocation', 'note' => 'We are moving to a new city.', 'requested_last_day' => '2027-03-31',
        ]);
    }
}
