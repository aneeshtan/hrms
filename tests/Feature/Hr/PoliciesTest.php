<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Policies\Audience;
use App\Hr\Policies\PolicyLibrary;
use App\Models\Department;
use App\Models\Document;
use App\Models\EmployeeProfile;
use App\Models\HrGrade;
use App\Models\HrPolicy;
use App\Models\HrPolicyReminder;
use App\Models\HrPolicySignature;
use App\Models\HrPolicyVersion;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use LogicException;
use Tests\TestCase;

/** Policies and handbooks: the library HR keeps, reading and signing, who has signed, and the reminders. */
class PoliciesTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $person;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-02-02 06:00:00', 'UTC'));
        Storage::fake(config('hr.documents.disk'));

        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->person = User::factory()->role(Role::Employee)->create(['name' => 'Sami Staff']);
        $this->other = User::factory()->role(Role::Employee)->create(['name' => 'Omar Other']);
    }

    public function test_hr_adds_a_policy_and_a_person_opens_and_signs_it_once(): void
    {
        $this->actingAsStaff($this->person)->get(route('hr.policies.index'))->assertOk()
            ->assertSee('Policies and handbooks')->assertSee('No policy has been published for you yet.')->assertDontSee('Policy library');
        $this->actingAsStaff($this->hr)->get(route('hr.policies.index'))->assertOk()->assertSee('Policy library (0)')->assertSee('Add a policy or handbook');

        $this->add(['title' => 'Code of conduct', 'summary' => 'How we behave at work.', 'important' => 1])
            ->assertSessionHasNoErrors()->assertSessionHas('hr_status', 'Code of conduct is in the library.');

        $policy = HrPolicy::query()->sole();
        $version = HrPolicyVersion::query()->sole();
        $stored = Document::query()->sole();
        $this->assertSame($version->id, $policy->current_version_id);
        $this->assertTrue($policy->requires_signature && $policy->important && $policy->forEveryone());
        $this->assertSame('1.0', $version->version_label);
        $this->assertSame('2027-01-01', $version->effective_on->toDateString());
        $this->assertSame($stored->id, $version->document_id);
        $this->assertSame('hr_policy', $stored->category);
        $this->assertSame('application/pdf', $stored->mime_type);
        $this->assertTrue($stored->documentable->is($version));

        $this->actingAsStaff($this->person)->get(route('hr.policies.index'))->assertOk()
            ->assertSee('Waiting for your signature (1)')->assertSee('Code of conduct')->assertSee('How we behave at work.')
            ->assertSee('I have read and accept this policy')->assertSee(route('hr.policies.open', $version), false);
        $this->actingAsStaff($this->person)->get(route('hr.index'))->assertOk()->assertSee('Read and sign a policy');

        $this->actingAsStaff($this->person)->get(route('hr.policies.open', $version))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAsStaff($this->person)->get(route('hr.policies.download', $version))->assertOk();
        $this->actingAsStaff($this->person)->get(route('documents.view', $stored))->assertOk();

        // The box must be ticked.
        $this->actingAsStaff($this->person)->post(route('hr.policies.sign', $policy))->assertSessionHasErrors('accept');
        $this->assertSame(0, HrPolicySignature::query()->count());

        $this->actingAsStaff($this->person)->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->post(route('hr.policies.sign', $policy), ['accept' => 1])->assertSessionHas('hr_status');

        $signature = HrPolicySignature::query()->sole();
        $this->assertSame($this->person->id, $signature->user_id);
        $this->assertSame($version->id, $signature->hr_policy_version_id);
        $this->assertSame('203.0.113.9', $signature->ip);
        $this->assertSame('2027-02-02 06:00:00', $signature->signed_at->toDateTimeString());

        $this->actingAsStaff($this->person)->post(route('hr.policies.sign', $policy), ['accept' => 1])
            ->assertSessionHas('hr_error', 'You have already accepted this version of the policy.');
        $this->assertSame(1, HrPolicySignature::query()->count());

        $this->actingAsStaff($this->person)->get(route('hr.policies.index'))->assertDontSee('Waiting for your signature')->assertSee('Signed on 2 Feb 2027');
        $this->actingAsStaff($this->person)->get(route('hr.index'))->assertDontSee('Read and sign a policy');

        // HR sees how many have signed, and who has and who has not on the policy's own page.
        $this->actingAsStaff($this->hr)->get(route('hr.policies.index'))->assertOk()
            ->assertSee('Policy library (1)')->assertSee('1 of 3 signed')->assertSee('Who has signed and who has not');
        $this->actingAsStaff($this->hr)->get(route('hr.policies.people', $policy))->assertOk()
            ->assertSeeInOrder(['Hana HR', 'Not signed', 'Omar Other', 'Not signed', 'Sami Staff', 'Signed']);
    }

    public function test_a_signature_is_never_changed_or_removed_and_nobody_signs_for_someone_else(): void
    {
        $policy = HrPolicy::factory()->create();

        // Signing is always for the signed-in person, whatever is posted with it.
        $this->actingAsStaff($this->hr)->post(route('hr.policies.sign', $policy), ['accept' => 1, 'user_id' => $this->person->id, 'member' => $this->person->id]);
        $signature = HrPolicySignature::query()->sole();
        $this->assertSame($this->hr->id, $signature->user_id);
        $this->assertSame(1, app(PolicyLibrary::class)->waitingCount($this->person));

        foreach (['delete', 'put', 'patch'] as $method) {
            $this->actingAsStaff($this->hr)->{$method}(route('hr.policies.sign', $policy))->assertStatus(405);
        }

        try {
            $signature->delete();
            $this->fail('A signature was removed.');
        } catch (LogicException) {
            $this->assertSame(1, HrPolicySignature::query()->count());
        }

        $this->expectException(LogicException::class);
        $signature->update(['user_id' => $this->person->id]);
    }

    public function test_only_hr_manages_the_library_and_only_a_pdf_up_to_15_mb_is_kept(): void
    {
        $policy = HrPolicy::factory()->create(['title' => 'Travel policy']);

        $staff = $this->actingAsStaff($this->person);
        $staff->post(route('hr.policies.store'), $this->fields())->assertForbidden();
        $staff->put(route('hr.policies.update', $policy), $this->fields(['title' => 'Mine now']))->assertForbidden();
        $staff->put(route('hr.policies.archive', $policy))->assertForbidden();
        $staff->post(route('hr.policies.remind', $policy))->assertForbidden();
        $staff->post(route('hr.policies.campaign'))->assertForbidden();
        $this->assertSame('Travel policy', $policy->fresh()->title);
        $this->assertNull($policy->fresh()->archived_at);

        $this->add(['pdf' => null])->assertSessionHasErrors('pdf');
        $this->add(['pdf' => UploadedFile::fake()->create('policy.docx', 20, 'application/msword')])->assertSessionHasErrors('pdf');
        // A file that only carries a PDF's name is caught by its content.
        $this->add(['pdf' => UploadedFile::fake()->createWithContent('policy.pdf', 'This is only text with a pdf name.')])
            ->assertSessionHas('hr_error', 'The policy was not added: Upload the policy as a PDF.');
        $this->add(['pdf' => UploadedFile::fake()->createWithContent('big.pdf', $this->pdfBytes().str_repeat('0', PolicyLibrary::MAX_BYTES))])->assertSessionHasErrors('pdf');
        $this->add(['version_label' => '', 'effective_on' => ''])->assertSessionHasErrors(['version_label', 'effective_on']);
        $this->add(['category' => 'memo'])->assertSessionHasErrors('category');
        $this->add(['department_id' => 99999])->assertSessionHasErrors('department_id');
        $this->assertSame(1, HrPolicy::query()->count());
        $this->assertSame(0, Document::query()->count());

        // A PDF larger than the store's usual 10 MB limit, but within 15 MB, is kept.
        $this->add(['title' => 'Staff handbook', 'category' => 'handbook', 'pdf' => UploadedFile::fake()->createWithContent('handbook.pdf', $this->pdfBytes().str_repeat('0', 11 * 1024 * 1024))])
            ->assertSessionHasNoErrors()->assertSessionHas('hr_status');
        $this->assertSame('Staff handbook', HrPolicy::query()->where('category', 'handbook')->sole()->title);
        $this->assertSame(10 * 1024 * 1024, config('hr.documents.max_bytes'));
    }

    public function test_a_policy_limited_to_a_department_is_shown_to_and_opened_by_that_department_only(): void
    {
        $operations = Department::factory()->create(['name' => 'Operations']);
        $this->person->forceFill(['department_id' => $operations->id])->save();

        $this->add(['title' => 'Warehouse safety', 'department_id' => $operations->id])->assertSessionHasNoErrors();
        $this->add(['title' => 'Code of conduct'])->assertSessionHasNoErrors();

        $limited = HrPolicy::query()->where('title', 'Warehouse safety')->sole();
        $version = $limited->currentVersion;
        $library = app(PolicyLibrary::class);

        $this->assertSame(2, $library->waitingCount($this->person));
        $this->assertSame(1, $library->waitingCount($this->other));

        $this->actingAsStaff($this->person)->get(route('hr.policies.index'))->assertSee('Warehouse safety')->assertSee('Code of conduct');
        $this->actingAsStaff($this->other)->get(route('hr.policies.index'))->assertDontSee('Warehouse safety')->assertSee('Code of conduct');

        // Someone the policy is not for cannot open its PDF by any address, or sign it.
        $this->actingAsStaff($this->person)->get(route('hr.policies.open', $version))->assertOk();
        $this->actingAsStaff($this->other)->get(route('hr.policies.open', $version))->assertForbidden();
        $this->actingAsStaff($this->other)->get(route('hr.policies.download', $version))->assertForbidden();
        $this->actingAsStaff($this->other)->get(route('documents.view', $version->document_id))->assertForbidden();
        $this->actingAsStaff($this->other)->get(route('documents.download', $version->document_id))->assertForbidden();
        $this->actingAsStaff($this->other)->post(route('hr.policies.sign', $limited), ['accept' => 1])->assertSessionHas('hr_error', 'This policy is not addressed to you.');
        $this->assertSame(0, HrPolicySignature::query()->count());

        // HR opens it, and sees only the department in the list of who has to sign.
        $this->actingAsStaff($this->hr)->get(route('hr.policies.open', $version))->assertOk();
        $this->actingAsStaff($this->hr)->get(route('hr.policies.index'))->assertSee('For Operations')->assertSee('0 of 1 signed')->assertSee('0 of 3 signed');
    }

    public function test_a_policy_limited_to_a_company_grade_or_country_reaches_only_the_people_in_it(): void
    {
        if (! Schema::hasTable('hr_companies') || ! Schema::hasTable('hr_grades') || ! Schema::hasColumn('employee_profiles', 'company_id')) {
            $this->markTestSkipped('The organisation tables are not there.');
        }

        $now = ['created_at' => now(), 'updated_at' => now()];
        $dubai = DB::table('hr_companies')->insertGetId(['name' => 'Westwind Dubai', 'country' => 'AE'] + $now);
        $delhi = DB::table('hr_companies')->insertGetId(['name' => 'Westwind Delhi', 'country' => 'IN'] + $now);
        $senior = DB::table('hr_grades')->insertGetId(['code' => 'G5', 'name' => 'Senior'] + $now);
        EmployeeProfile::factory()->create(['user_id' => $this->person->id, 'company_id' => $dubai, 'grade_id' => $senior]);
        EmployeeProfile::factory()->create(['user_id' => $this->other->id, 'company_id' => $delhi]);

        $this->add(['title' => 'Dubai office rules', 'company_id' => $dubai])->assertSessionHasNoErrors();
        $this->add(['title' => 'Senior travel class', 'grade_mode' => 'only', 'grade_ids' => [$senior]])->assertSessionHasNoErrors();
        $this->add(['title' => 'India leave rules', 'country_code' => 'IN'])->assertSessionHasNoErrors();
        $this->add(['title' => 'Nowhere', 'country_code' => 'ZZ'])->assertSessionHasErrors('country_code');
        $this->add(['title' => 'Nobody', 'company_id' => 99999])->assertSessionHasErrors('company_id');

        $this->actingAsStaff($this->person)->get(route('hr.policies.index'))
            ->assertSee('Dubai office rules')->assertSee('Senior travel class')->assertDontSee('India leave rules');
        $this->actingAsStaff($this->other)->get(route('hr.policies.index'))
            ->assertSee('India leave rules')->assertDontSee('Dubai office rules')->assertDontSee('Senior travel class');

        // HR has no company on file here, so none of the three is addressed to them.
        $this->assertSame(0, app(PolicyLibrary::class)->waitingCount($this->hr));
        $this->actingAsStaff($this->other)->get(route('hr.policies.open', HrPolicy::query()->where('title', 'Dubai office rules')->sole()->current_version_id))->assertForbidden();
    }

    public function test_a_policy_is_for_several_grades_or_for_everyone_except_some(): void
    {
        [$junior, $senior, $director] = array_map(fn (string $name): int => HrGrade::factory()->create(['code' => substr($name, 0, 3), 'name' => $name])->id, ['Junior', 'Senior', 'Director']);
        $third = User::factory()->role(Role::Employee)->create(['name' => 'Dina Director']);
        EmployeeProfile::factory()->create(['user_id' => $this->person->id, 'grade_id' => $junior]);
        EmployeeProfile::factory()->create(['user_id' => $this->other->id, 'grade_id' => $senior]);
        EmployeeProfile::factory()->create(['user_id' => $third->id, 'grade_id' => $director]);

        $this->add(['title' => 'Overtime rules', 'grade_mode' => 'only', 'grade_ids' => [$junior, $senior]])->assertSessionHasNoErrors();
        $this->add(['title' => 'Timekeeping', 'grade_mode' => 'except', 'grade_ids' => [$senior, $director]])->assertSessionHasNoErrors();
        $this->add(['title' => 'Code of conduct', 'grade_mode' => 'all', 'grade_ids' => [$senior]])->assertSessionHasNoErrors();
        $this->add(['title' => 'No grade ticked', 'grade_mode' => 'except'])->assertSessionHasErrors('grade_ids');
        $this->add(['title' => 'Unknown grade', 'grade_mode' => 'only', 'grade_ids' => [99999]])->assertSessionHasErrors('grade_ids.0');

        $sees = fn (User $user): array => HrPolicy::query()->orderBy('title')->get()
            ->filter(fn (HrPolicy $policy): bool => app(Audience::class)->includes($policy, app(Audience::class)->facts(collect([$user]))[$user->id]))->pluck('title')->values()->all();
        $this->assertSame(['Code of conduct', 'Overtime rules', 'Timekeeping'], $sees($this->person));
        $this->assertSame(['Code of conduct', 'Overtime rules'], $sees($this->other));
        $this->assertSame(['Code of conduct'], $sees($third));
        // No grade on file: not in a list of grades, and not one of those left out.
        $this->assertSame(['Code of conduct', 'Timekeeping'], $sees($this->hr));
        $this->assertTrue(HrPolicy::query()->where('title', 'Code of conduct')->sole()->forEveryone());

        $this->actingAsStaff($this->hr)->get(route('hr.policies.index'))->assertOk()
            ->assertSee('For Junior and Senior')->assertSee('For every grade except Senior and Director');

        $policy = HrPolicy::query()->where('title', 'Timekeeping')->sole();
        $this->put(route('hr.policies.update', $policy), $this->fields(['title' => 'Timekeeping', 'pdf' => null, 'version_label' => '', 'effective_on' => '', 'grade_mode' => 'all']))->assertSessionHasNoErrors();
        $this->assertTrue($policy->fresh()->forEveryone());
    }

    public function test_a_new_version_keeps_the_old_one_and_everyone_signs_again(): void
    {
        $this->add(['title' => 'Code of conduct'])->assertSessionHasNoErrors();
        $policy = HrPolicy::query()->sole();
        $first = $policy->currentVersion;

        $this->actingAsStaff($this->person)->post(route('hr.policies.sign', $policy), ['accept' => 1]);
        $this->assertSame(0, app(PolicyLibrary::class)->waitingCount($this->person));

        // Changing only the details keeps the version and the signature.
        $this->actingAsStaff($this->hr)->put(route('hr.policies.update', $policy), $this->fields(['title' => 'Code of conduct', 'summary' => 'Updated summary', 'pdf' => null, 'version_label' => '', 'effective_on' => '']))
            ->assertSessionHasNoErrors()->assertSessionHas('hr_status', 'Code of conduct is saved.');
        $this->assertSame($first->id, $policy->fresh()->current_version_id);
        $this->assertSame(0, app(PolicyLibrary::class)->waitingCount($this->person));

        // A PDF without a version label is refused.
        $this->actingAsStaff($this->hr)->put(route('hr.policies.update', $policy), $this->fields(['version_label' => '']))->assertSessionHasErrors('version_label');

        $this->actingAsStaff($this->hr)->put(route('hr.policies.update', $policy), $this->fields(['title' => 'Code of conduct', 'version_label' => '2.0', 'effective_on' => '2027-03-01']))
            ->assertSessionHasNoErrors()->assertSessionHas('hr_status', 'Version 2.0 of Code of conduct is now in force. Everyone it is for signs it again.');

        $policy->refresh();
        $this->assertSame(2, $policy->versions()->count());
        $this->assertNotSame($first->id, $policy->current_version_id);
        $this->assertSame('2.0', $policy->currentVersion->version_label);
        $this->assertSame(2, Document::query()->count());
        $this->assertSame(1, HrPolicySignature::query()->where('hr_policy_version_id', $first->id)->count());
        $this->assertSame(1, app(PolicyLibrary::class)->waitingCount($this->person));

        $this->actingAsStaff($this->person)->get(route('hr.policies.index'))->assertSee('Waiting for your signature (1)')->assertSee('Version 2.0');
        $this->actingAsStaff($this->person)->post(route('hr.policies.sign', $policy), ['accept' => 1])->assertSessionHas('hr_status');
        $this->assertSame(2, HrPolicySignature::query()->where('user_id', $this->person->id)->count());

        // The old version stays readable as history.
        $this->actingAsStaff($this->hr)->get(route('hr.policies.index'))->assertSee('Versions (2)')->assertSee('History')->assertSee(route('hr.policies.open', $first), false);
        $this->actingAsStaff($this->hr)->get(route('hr.policies.open', $first))->assertOk();
    }

    public function test_hr_reminds_the_people_who_have_not_signed_and_runs_a_sign_all_campaign(): void
    {
        $conduct = HrPolicy::factory()->create(['title' => 'Code of conduct']);
        $security = HrPolicy::factory()->create(['title' => 'Information security']);
        HrPolicy::factory()->readOnly()->create(['title' => 'Staff handbook']);
        $this->sign($conduct, $this->person);

        $this->actingAsStaff($this->hr)->post(route('hr.policies.remind', $conduct))
            ->assertSessionHas('hr_status', '2 people are reminded in the bell to sign Code of conduct.');

        $this->assertSame(0, $this->person->notifications()->count());
        $bell = $this->other->unreadNotifications()->sole();
        $this->assertSame(HrNotice::POLICY_TO_SIGN, $bell->data['kind']);
        $this->assertSame('Code of conduct is waiting for your signature', $bell->data['title']);
        $this->assertSame(route('hr.policies.index'), $bell->data['url']);

        $this->actingAsStaff($this->hr)->post(route('hr.policies.campaign'))
            ->assertSessionHas('hr_status', '3 people are reminded in the bell about every policy they still have to sign.');

        $this->assertSame('Information security is waiting for your signature', $this->person->unreadNotifications()->sole()->data['title']);
        $campaign = $this->other->unreadNotifications()->get()->firstWhere('data.title', '2 policies are waiting for your signature');
        $this->assertNotNull($campaign);
        $this->assertSame('Code of conduct, Information security. Read and accept them on the Policies page.', $campaign->data['body']);

        $this->sign($security, $this->person);
        $this->sign($conduct, $this->other);
        $this->sign($security, $this->other);
        $this->sign($conduct, $this->hr);
        $this->sign($security, $this->hr);
        $this->actingAsStaff($this->hr)->post(route('hr.policies.campaign'))->assertSessionHas('hr_status', 'Nobody is left to remind: every policy is signed.');
    }

    public function test_the_daily_command_reminds_about_important_policies_once_every_seven_days(): void
    {
        $important = HrPolicy::factory()->important()->create(['title' => 'Anti-bribery']);
        HrPolicy::factory()->create(['title' => 'Dress code']);
        $limited = HrPolicy::factory()->important()->create(['title' => 'Elsewhere', 'department_id' => Department::factory()->create()->id]);
        $this->sign($important, $this->other);

        $this->artisan('hr:policy-reminders')->expectsOutput('2 people reminded about policies.')->assertSuccessful();

        $bell = $this->person->unreadNotifications()->sole();
        $this->assertSame(HrNotice::POLICY_TO_SIGN, $bell->data['kind']);
        $this->assertSame('Anti-bribery is waiting for your signature', $bell->data['title']);
        $this->assertSame(0, $this->other->notifications()->count());
        $this->assertSame('2027-02-02', HrPolicyReminder::query()->where('user_id', $this->person->id)->where('hr_policy_id', $important->id)->sole()->last_reminded_on->toDateString());
        $this->assertSame(0, HrPolicyReminder::query()->where('hr_policy_id', $limited->id)->count());

        // The same day and the six days after: nothing more.
        $this->artisan('hr:policy-reminders')->expectsOutput('0 people reminded about policies.');
        $this->travelTo(CarbonImmutable::parse('2027-02-08 06:00:00', 'UTC'));
        $this->artisan('hr:policy-reminders')->expectsOutput('0 people reminded about policies.');
        $this->assertSame(1, $this->person->notifications()->count());

        // Seven days on: once more, and not for someone who has signed in between.
        $this->sign($important, $this->hr);
        $this->travelTo(CarbonImmutable::parse('2027-02-09 06:00:00', 'UTC'));
        $this->artisan('hr:policy-reminders')->expectsOutput('1 person reminded about policies.');
        $this->assertSame(2, $this->person->notifications()->count());
        $this->assertSame(1, $this->hr->notifications()->count());
    }

    public function test_a_yearly_policy_needs_a_fresh_signature_after_twelve_months(): void
    {
        $yearly = HrPolicy::factory()->resignYearly()->create(['title' => 'Confidentiality']);
        $once = HrPolicy::factory()->create(['title' => 'Dress code']);
        $library = app(PolicyLibrary::class);

        foreach ([$this->hr, $this->person, $this->other] as $user) {
            $this->sign($yearly, $user);
            $this->sign($once, $user);
        }

        $this->travelTo(CarbonImmutable::parse('2028-02-01 06:00:00', 'UTC'));
        $this->assertSame(0, $library->waitingCount($this->person));
        $this->artisan('hr:policy-reminders')->expectsOutput('0 people reminded about policies.');

        $this->travelTo(CarbonImmutable::parse('2028-02-03 06:00:00', 'UTC'));
        $this->assertSame(1, $library->waitingCount($this->person));
        $this->actingAsStaff($this->person)->get(route('hr.policies.index'))->assertSee('Waiting for your signature (1)')->assertSee('Sign again: a year has passed');
        $this->actingAsStaff($this->hr)->get(route('hr.policies.people', $yearly))->assertSee('Signed over a year ago');

        $this->artisan('hr:policy-reminders')->expectsOutput('3 people reminded about policies.');
        $this->assertSame('Confidentiality is waiting for your signature', $this->person->unreadNotifications()->sole()->data['title']);

        $this->actingAsStaff($this->person)->post(route('hr.policies.sign', $yearly), ['accept' => 1])->assertSessionHas('hr_status');
        $this->assertSame(2, HrPolicySignature::query()->where('user_id', $this->person->id)->where('hr_policy_id', $yearly->id)->count());
        $this->assertSame(0, $library->waitingCount($this->person));
    }

    public function test_a_new_joiner_is_told_once_that_their_policy_pack_is_ready(): void
    {
        HrPolicy::factory()->important()->create(['title' => 'Anti-bribery']);
        HrPolicy::factory()->create(['title' => 'Dress code']);
        HrPolicy::factory()->readOnly()->create(['title' => 'Staff handbook']);
        EmployeeProfile::factory()->create(['user_id' => $this->person->id, 'joined_on' => '2027-01-25']);
        EmployeeProfile::factory()->create(['user_id' => $this->other->id, 'joined_on' => '2026-06-01']);

        $this->artisan('hr:policy-reminders')->assertSuccessful();

        $pack = $this->person->unreadNotifications()->sole();
        $this->assertSame(HrNotice::POLICY_PACK, $pack->data['kind']);
        $this->assertSame('Your policy pack is ready to read and sign (2 policies)', $pack->data['title']);
        $this->assertSame('Anti-bribery, Dress code. Read and accept them on the Policies page.', $pack->data['body']);
        $this->assertSame(HrNotice::POLICY_TO_SIGN, $this->other->unreadNotifications()->sole()->data['kind']);

        // Never a second pack notice; the weekly reminder about the important policy follows a week later.
        $this->artisan('hr:policy-reminders');
        $this->assertSame(1, $this->person->notifications()->count());

        $this->travelTo(CarbonImmutable::parse('2027-02-09 06:00:00', 'UTC'));
        $this->artisan('hr:policy-reminders');
        $kinds = $this->person->notifications()->get()->pluck('data.kind')->countBy()->all();
        $this->assertEqualsCanonicalizing([HrNotice::POLICY_PACK => 1, HrNotice::POLICY_TO_SIGN => 1], $kinds);
        $this->assertCount(2, $kinds);
    }

    public function test_an_archived_policy_is_no_longer_asked_for_and_its_signatures_are_kept(): void
    {
        $this->add(['title' => 'Old travel policy'])->assertSessionHasNoErrors();
        $policy = HrPolicy::query()->sole();
        $this->sign($policy, $this->other);

        $this->actingAsStaff($this->hr)->put(route('hr.policies.archive', $policy), ['archived' => 1])->assertSessionHas('hr_status');
        $this->assertNotNull($policy->fresh()->archived_at);
        $this->assertSame(1, HrPolicySignature::query()->count());

        $this->actingAsStaff($this->person)->get(route('hr.policies.index'))->assertSee('No policy has been published for you yet.');
        $this->actingAsStaff($this->person)->get(route('hr.policies.open', $policy->current_version_id))->assertForbidden();
        $this->actingAsStaff($this->person)->post(route('hr.policies.sign', $policy), ['accept' => 1])->assertSessionHas('hr_error');
        $this->actingAsStaff($this->hr)->post(route('hr.policies.remind', $policy));
        $this->artisan('hr:policy-reminders')->expectsOutput('0 people reminded about policies.');
        $this->assertSame(0, $this->person->notifications()->count());

        $this->actingAsStaff($this->hr)->get(route('hr.policies.index'))->assertSee('Archived')->assertSee('Put back in the library');
        $this->actingAsStaff($this->hr)->put(route('hr.policies.archive', $policy), ['archived' => 0]);
        $this->assertNull($policy->fresh()->archived_at);
        $this->assertSame(1, app(PolicyLibrary::class)->waitingCount($this->person));
    }

    /** @param  array<string, mixed>  $overrides */
    private function add(array $overrides = []): TestResponse
    {
        return $this->actingAsStaff($this->hr)->post(route('hr.policies.store'), $this->fields($overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function fields(array $overrides = []): array
    {
        return array_filter($overrides + [
            'title' => 'SAMPLE policy',
            'category' => 'policy',
            'version_label' => '1.0',
            'effective_on' => '2027-01-01',
            'requires_signature' => 1,
            'pdf' => UploadedFile::fake()->createWithContent('policy.pdf', $this->pdfBytes()),
        ], fn (mixed $value): bool => $value !== null);
    }

    private function pdfBytes(): string
    {
        return "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
    }

    private function sign(HrPolicy $policy, User $user): void
    {
        app(PolicyLibrary::class)->sign($policy->fresh(), $user, '127.0.0.1');
    }
}
