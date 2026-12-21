<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Engage\Recognition;
use App\Models\AuditLog;
use App\Models\HrAnnouncement;
use App\Models\HrAwardNomination;
use App\Models\HrAwardWindow;
use App\Models\HrThanks;
use App\Models\User;
use App\Notifications\HrNotice;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Thank-you messages, announcements and peer award nominations with a certificate for winners. */
class RecognitionTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $person;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        // A Wednesday.
        $this->travelTo(CarbonImmutable::parse('2027-03-10 06:00:00', 'UTC'));

        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->person = User::factory()->role(Role::Employee)->create(['name' => 'Sami Staff']);
        $this->other = User::factory()->role(Role::Employee)->create(['name' => 'Omar Other']);
    }

    public function test_the_page_renders_for_staff_and_for_hr(): void
    {
        $this->actingAsStaff($this->person)->get(route('hr.recognition.index'))->assertOk()
            ->assertSee('Say thank you')
            ->assertSee('Going the extra mile')
            ->assertSee('There are no announcements at the moment.')
            ->assertSee('Nominations are closed at the moment.')
            ->assertDontSee('Post an announcement')
            ->assertDontSee('Nomination windows')
            ->assertDontSee('Company values');

        $this->actingAsStaff($this->hr)->get(route('hr.recognition.index'))->assertOk()
            ->assertSee('Post an announcement')
            ->assertSee('Nominations to decide (0)')
            ->assertSee('Nomination windows')
            ->assertSee('value="2027-08-01"', false)
            ->assertSee('value="2027-08-31"', false)
            ->assertSee('Company values');
    }

    public function test_a_person_thanks_a_colleague_but_never_themselves(): void
    {
        $thank = fn (array $data) => $this->actingAsStaff($this->person)->post(route('hr.recognition.thanks.store'), $data);

        $thank(['to' => $this->person->id, 'value' => 'Teamwork', 'message' => 'Well done me'])->assertSessionHas('hr_error', 'A thank-you is for a colleague, not for yourself.');
        $thank(['to' => $this->other->id, 'value' => 'Being nice', 'message' => 'Thanks'])->assertSessionHas('hr_error', 'Pick one of the company values.');
        $thank(['to' => $this->other->id, 'value' => 'Teamwork', 'message' => str_repeat('a', 301)])->assertSessionHasErrors('message');
        $thank(['to' => User::factory()->inactive()->create()->id, 'value' => 'Teamwork', 'message' => 'Thanks'])->assertNotFound();
        $this->assertSame(0, HrThanks::query()->count());

        $thank(['to' => $this->other->id, 'value' => 'Teamwork', 'message' => 'Covered my shipments while I was out'])->assertSessionHas('hr_status');

        $thanks = HrThanks::query()->sole();
        $this->assertSame([$this->person->id, $this->other->id], [$thanks->from_user_id, $thanks->to_user_id]);
        $bell = $this->other->unreadNotifications()->sole();
        $this->assertSame(HrNotice::THANKED, $bell->data['kind']);
        $this->assertSame('Sami Staff thanked you: Teamwork', $bell->data['title']);
        $this->assertSame(0, $this->person->notifications()->count());
    }

    public function test_the_page_lists_this_weeks_thanks_and_this_months_counts_and_hr_hides_a_message(): void
    {
        HrThanks::factory()->create(['from_user_id' => $this->person->id, 'to_user_id' => $this->other->id, 'message' => 'Fresh thanks']);
        HrThanks::factory()->create(['from_user_id' => $this->hr->id, 'to_user_id' => $this->other->id, 'message' => 'Earlier this month', 'created_at' => '2027-03-02 08:00:00']);
        HrThanks::factory()->create(['from_user_id' => $this->hr->id, 'to_user_id' => $this->person->id, 'message' => 'Last month', 'created_at' => '2027-02-20 08:00:00']);

        $this->actingAsStaff($this->person)->get(route('hr.recognition.index'))->assertOk()
            ->assertSee('This week (1)')
            ->assertSee('Fresh thanks')
            ->assertDontSee('Earlier this month')
            ->assertDontSee('Last month')
            ->assertSeeInOrder(['Thank-yous in March', 'Omar Other', '2']);

        $recognition = app(Recognition::class);
        $this->assertSame([['name' => 'Omar Other', 'total' => 2]], $recognition->monthCounts()->all());

        $fresh = HrThanks::query()->where('message', 'Fresh thanks')->sole();
        $this->actingAsStaff($this->person)->put(route('hr.recognition.thanks.hide', $fresh))->assertForbidden();
        $this->actingAsStaff($this->hr)->put(route('hr.recognition.thanks.hide', $fresh))->assertSessionHas('hr_status');

        $this->assertNotNull($fresh->fresh()->hidden_at);
        $this->assertSame($this->hr->id, AuditLog::query()->where('action', 'hr_thanks_hidden')->sole()->user_id);
        $this->actingAsStaff($this->person)->get(route('hr.recognition.index'))->assertSee('This week (0)')->assertDontSee('Fresh thanks');
        $this->assertSame([['name' => 'Omar Other', 'total' => 1]], $recognition->monthCounts()->all());
    }

    public function test_hr_edits_the_company_values(): void
    {
        $this->actingAsStaff($this->person)->put(route('hr.recognition.values'), ['values' => 'Mine'])->assertForbidden();
        $this->actingAsStaff($this->hr)->put(route('hr.recognition.values'), ['values' => "Kindness\n\n Speed \nKindness"])->assertSessionHas('hr_status');

        $this->assertSame(['Kindness', 'Speed'], app(Recognition::class)->values());
        $this->actingAsStaff($this->person)->post(route('hr.recognition.thanks.store'), ['to' => $this->other->id, 'value' => 'Teamwork', 'message' => 'Thanks'])->assertSessionHas('hr_error');
        $this->actingAsStaff($this->person)->post(route('hr.recognition.thanks.store'), ['to' => $this->other->id, 'value' => 'Speed', 'message' => 'Thanks'])->assertSessionHas('hr_status');
    }

    public function test_hr_posts_an_announcement_everyone_is_told_and_it_leaves_when_it_expires(): void
    {
        $data = ['title' => 'Office closed on Friday', 'body' => 'The office is closed for the public holiday.', 'is_pinned' => '1', 'expires_on' => '2027-03-12'];

        $this->actingAsStaff($this->person)->post(route('hr.recognition.announcements.store'), $data)->assertForbidden();
        $this->actingAsStaff($this->hr)->post(route('hr.recognition.announcements.store'), ['expires_on' => '2027-03-01'] + $data)->assertSessionHasErrors('expires_on');
        $this->assertSame(0, HrAnnouncement::query()->count());

        $this->actingAsStaff($this->hr)->post(route('hr.recognition.announcements.store'), $data)->assertSessionHas('hr_status');

        $announcement = HrAnnouncement::query()->sole();
        $this->assertTrue($announcement->is_pinned);
        foreach ([$this->person, $this->other] as $member) {
            $bell = $member->unreadNotifications()->sole();
            $this->assertSame(HrNotice::ANNOUNCEMENT, $bell->data['kind']);
            $this->assertSame('Office closed on Friday', $bell->data['title']);
        }
        $this->assertSame(0, $this->hr->notifications()->count());

        $this->actingAsStaff($this->person)->get(route('hr.recognition.index'))->assertOk()->assertSee('shown until 12 Mar 2027')->assertSee('Pinned');

        $this->travelTo(CarbonImmutable::parse('2027-03-13 06:00:00', 'UTC'));
        $this->actingAsStaff($this->person)->get(route('hr.recognition.index'))->assertOk()->assertSee('There are no announcements at the moment.')->assertDontSee('shown until 12 Mar 2027');

        $this->actingAsStaff($this->person)->delete(route('hr.recognition.announcements.destroy', $announcement))->assertForbidden();
        $this->actingAsStaff($this->hr)->delete(route('hr.recognition.announcements.destroy', $announcement))->assertSessionHas('hr_status');
        $this->assertSame(0, HrAnnouncement::query()->count());
    }

    public function test_hr_opens_a_nomination_window_and_staff_cannot(): void
    {
        $data = ['name' => 'Spark awards 2027', 'opens_on' => '2027-08-01', 'closes_on' => '2027-08-31'];

        $this->actingAsStaff($this->person)->post(route('hr.recognition.windows.store'), $data)->assertForbidden();
        $this->actingAsStaff($this->hr)->post(route('hr.recognition.windows.store'), ['closes_on' => '2027-07-01'] + $data)->assertSessionHas('hr_error');
        $this->assertSame(0, HrAwardWindow::query()->count());

        $this->actingAsStaff($this->hr)->post(route('hr.recognition.windows.store'), $data)->assertSessionHas('hr_status');
        $this->assertSame('1 Aug 2027 to 31 Aug 2027', HrAwardWindow::query()->sole()->period());
        $this->actingAsStaff($this->hr)->get(route('hr.recognition.index'))->assertSee('Not open yet');
    }

    public function test_a_colleague_is_nominated_once_inside_the_window_and_never_by_themselves(): void
    {
        $window = HrAwardWindow::factory()->create(['name' => 'Spark awards']);
        $closed = HrAwardWindow::factory()->closed()->create(['name' => 'Last year']);
        $nominate = fn (array $data) => $this->actingAsStaff($this->person)->post(route('hr.recognition.nominations.store'), $data + ['reason' => 'Always helps the whole team out']);

        $nominate(['window' => $window->id, 'nominee' => $this->person->id])->assertSessionHas('hr_error', 'You cannot nominate yourself.');
        $nominate(['window' => $closed->id, 'nominee' => $this->other->id])->assertSessionHas('hr_error');
        $nominate(['window' => $window->id, 'nominee' => $this->other->id, 'reason' => 'Nice'])->assertSessionHasErrors('reason');
        $this->assertSame(0, HrAwardNomination::query()->count());

        $this->actingAsStaff($this->person)->get(route('hr.recognition.index'))->assertSee('Spark awards (open until')->assertDontSee('Last year (open until');

        $nominate(['window' => $window->id, 'nominee' => $this->other->id])->assertSessionHas('hr_status', 'Your nomination of Omar Other is with HR.');
        $nominate(['window' => $window->id, 'nominee' => $this->other->id])->assertSessionHas('hr_error', 'You have already nominated Omar Other for Spark awards.');

        $nomination = HrAwardNomination::query()->sole();
        $this->assertSame(HrAwardNomination::PENDING, $nomination->status);
        $this->assertStringNotContainsString('helps', (string) DB::table('hr_award_nominations')->value('reason'));

        // The day after the window closes nothing more is taken.
        $this->travelTo(CarbonImmutable::parse($window->closes_on->addDay()->toDateString().' 06:00:00', 'UTC'));
        $nominate(['window' => $window->id, 'nominee' => $this->hr->id])->assertSessionHas('hr_error');
        $this->assertSame(1, HrAwardNomination::query()->count());

        // The reason is for HR only.
        $this->actingAsStaff($this->other)->get(route('hr.recognition.index'))->assertDontSee('Always helps the whole team out');
        $this->actingAsStaff($this->hr)->get(route('hr.recognition.index'))->assertSee('Nominations to decide (1)')->assertSee('Always helps the whole team out');
    }

    public function test_hr_validates_and_names_a_winner_and_only_then_is_there_a_certificate(): void
    {
        $nomination = HrAwardNomination::factory()->create(['nominator_id' => $this->person->id, 'nominee_id' => $this->other->id, 'window_id' => HrAwardWindow::factory()->create(['name' => 'Spark awards'])->id]);
        $decide = fn (User $user, string $action) => $this->actingAsStaff($user)->put(route('hr.recognition.nominations.update', $nomination), ['action' => $action]);
        $certificate = fn (User $user) => $this->actingAsStaff($user)->get(route('hr.recognition.nominations.certificate', $nomination));

        $decide($this->other, 'validate')->assertForbidden();
        $certificate($this->other)->assertForbidden();
        $certificate($this->hr)->assertForbidden();

        // A winner has to be validated first.
        $decide($this->hr, 'winner')->assertSessionHas('hr_error', 'Validate the nomination before marking a winner.');
        $this->assertFalse($nomination->fresh()->is_winner);

        $decide($this->hr, 'validate')->assertSessionHas('hr_status');
        $this->assertSame(HrAwardNomination::VALIDATED, $nomination->fresh()->status);
        $certificate($this->other)->assertForbidden();

        $decide($this->hr, 'winner')->assertSessionHas('hr_status');
        $this->assertTrue($nomination->fresh()->hasCertificate());
        $this->assertTrue(AuditLog::query()->where('action', 'hr_award_nomination_winner')->exists());

        $pdf = $certificate($this->other)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $certificate($this->hr)->assertOk();
        $certificate($this->person)->assertForbidden();

        $this->actingAsStaff($this->person)->get(route('hr.recognition.index'))->assertOk()->assertSee('Winners')->assertSee('Omar Other')->assertDontSee('Download PDF');
        $this->actingAsStaff($this->other)->get(route('hr.recognition.index'))->assertSee('Download PDF');

        // Rejecting takes the win, and the certificate, away.
        $decide($this->hr, 'reject')->assertSessionHas('hr_status');
        $this->assertFalse($nomination->fresh()->is_winner);
        $certificate($this->other)->assertForbidden();
    }

    public function test_hr_does_not_decide_a_nomination_they_made_or_received(): void
    {
        $received = HrAwardNomination::factory()->create(['nominator_id' => $this->person->id, 'nominee_id' => $this->hr->id]);
        $made = HrAwardNomination::factory()->create(['nominator_id' => $this->hr->id, 'nominee_id' => $this->other->id]);

        foreach ([$received, $made] as $nomination) {
            $this->actingAsStaff($this->hr)->put(route('hr.recognition.nominations.update', $nomination), ['action' => 'validate'])->assertSessionHas('hr_error');
            $this->assertSame(HrAwardNomination::PENDING, $nomination->fresh()->status);
        }
    }
}
