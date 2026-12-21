<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\DocumentKind;
use App\Hr\Welcome\MyStart;
use App\Models\EmployeeDocument;
use App\Models\EmployeeProfile;
use App\Models\HrDocumentSubmission;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/** Getting started: each person sees what their own record still needs from them. */
class MyStartTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $person;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2027-02-02 06:00:00', 'UTC'));
        $this->person = User::factory()->role(Role::Employee)->create(['name' => 'Sami Staff']);
    }

    /** @return array<string, string> step => state */
    private function states(): array
    {
        return app(MyStart::class)->steps($this->person->fresh())->map(fn (array $step): string => $step['state'])->all();
    }

    public function test_a_new_person_sees_what_is_missing_and_the_overview_points_to_the_next_step(): void
    {
        $this->assertSame(
            ['contact' => 'open', 'personal' => 'open', 'bank' => 'open', 'documents' => 'open', 'policies' => 'done', 'courses' => 'done', 'tasks' => 'done'],
            $this->states(),
        );

        $this->actingAsStaff($this->person)->get(route('hr.index'))->assertOk()
            ->assertSee('Finish setting up your record')->assertSee('3 of 7 steps done. Next: Add your phone and emergency contact.');

        $this->actingAsStaff($this->person)->get(route('hr.welcome'))->assertOk()
            ->assertSee('Step 1 of 7')->assertSee('Add your phone and emergency contact')->assertSee('Save and continue');

        // Saving from the wizard comes back to it, on the next step.
        $this->actingAsStaff($this->person)->put(route('hr.me.update'), ['personal_phone' => '+971 50 123 4567', 'emergency_contact' => 'Sara, sister, +971 55 765 4321', 'back' => 'welcome'])
            ->assertRedirect(route('hr.welcome'));
        $this->actingAsStaff($this->person->fresh())->get(route('hr.welcome'))->assertSee('Step 2 of 7')->assertSee('Complete your personal details');
    }

    public function test_documents_are_needed_until_each_is_on_file_and_valid_and_wait_while_hr_checks(): void
    {
        $this->actingAsStaff($this->person)->get(route('hr.welcome', ['step' => 'documents']))->assertOk()
            ->assertSee('Passport: not on file yet')->assertSee('Visa / work permit: not on file yet')->assertSee('Emirates ID: not on file yet')->assertSee('Send to HR');

        EmployeeDocument::factory()->create(['user_id' => $this->person->id, 'kind' => DocumentKind::Passport, 'expires_on' => '2030-01-01']);
        EmployeeDocument::factory()->create(['user_id' => $this->person->id, 'kind' => DocumentKind::EmiratesId, 'expires_on' => '2027-01-01']);
        HrDocumentSubmission::factory()->create(['user_id' => $this->person->id, 'kind' => DocumentKind::Visa]);

        $this->actingAsStaff($this->person)->get(route('hr.welcome', ['step' => 'documents']))
            ->assertSee('Passport: on file, expires 1 Jan 2030')
            ->assertSee('Visa / work permit: sent, HR is checking it')
            ->assertSee('Emirates ID: expired on 1 Jan 2027, send the renewed one');
        $this->assertSame('open', $this->states()['documents']);

        EmployeeDocument::query()->where('kind', 'emirates_id')->update(['expires_on' => '2029-01-01']);
        $this->assertSame('waiting', $this->states()['documents']);

        // A UAE national needs no visa.
        EmployeeProfile::factory()->create(['user_id' => $this->person->id, 'nationality' => 'Emirati']);
        HrDocumentSubmission::query()->delete();
        $this->assertSame('done', $this->states()['documents']);
    }

    public function test_a_complete_record_shows_no_card_and_says_so(): void
    {
        EmployeeProfile::factory()->create([
            'user_id' => $this->person->id, 'personal_phone' => '+971 50 123 4567', 'emergency_contact' => 'Sara, +971 55 765 4321',
            'date_of_birth' => '1990-05-05', 'nationality' => 'Emirati', 'gender' => 'male', 'marital_status' => 'single',
            'bank_name' => 'Emirates NBD', 'bank_account' => 'AE070331234567890123456',
        ]);
        EmployeeDocument::factory()->create(['user_id' => $this->person->id, 'kind' => DocumentKind::Passport, 'expires_on' => '2030-01-01']);
        EmployeeDocument::factory()->create(['user_id' => $this->person->id, 'kind' => DocumentKind::EmiratesId, 'expires_on' => '2030-01-01']);

        $this->assertSame(0, app(MyStart::class)->openCount($this->person->fresh()));
        $this->actingAsStaff($this->person)->get(route('hr.index'))->assertOk()->assertDontSee('Finish setting up your record');
        $this->actingAsStaff($this->person)->get(route('hr.welcome'))->assertOk()->assertSee('Your record is complete');
    }
}
