<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Helpdesk\RequestCategories;
use App\Models\HrRequest;
use App\Models\HrRequestReply;
use App\Models\User;
use App\Notifications\HrNotice;
use App\Settings\SettingsStore;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** The HR request queue: routing to HR or IT, the thread, who sees what, and the service targets. */
class HelpdeskTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $admin;

    private User $manager;

    private User $person;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        // Tuesday 2 February 2027, 10:00 in Dubai.
        $this->travelTo(CarbonImmutable::parse('2027-02-02 06:00:00', 'UTC'));

        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->admin = User::factory()->role(Role::Administrator)->create(['name' => 'Adam Admin']);
        $this->manager = User::factory()->role(Role::Manager)->create(['name' => 'Mona Manager']);
        $this->person = User::factory()->role(Role::Employee)->create(['name' => 'Sami Staff', 'reports_to_id' => $this->manager->id]);
        $this->other = User::factory()->role(Role::Employee)->create(['name' => 'Omar Other']);
    }

    public function test_a_request_goes_to_hr_with_its_targets_and_its_details_are_encrypted(): void
    {
        $this->raise($this->person, 'payroll_question', 'January payslip', 'My housing allowance of 3,000 is missing.')
            ->assertSessionHas('hr_status');

        $request = HrRequest::query()->sole();
        $this->assertSame([$this->person->id, HrRequest::QUEUE_HR, HrRequest::OPEN, false], [$request->user_id, $request->queue, $request->status, $request->confidential]);
        // Eight office hours from 10:00 is the close of the same day; three working days later is Friday.
        $this->assertSame('2027-02-02 14:00:00', $request->first_response_due_at->toDateTimeString());
        $this->assertSame('2027-02-05 14:00:00', $request->resolution_due_at->toDateTimeString());
        $this->assertStringNotContainsString('3,000', (string) DB::table('hr_requests')->value('details'));

        $bell = $this->hr->unreadNotifications()->sole();
        $this->assertSame(HrNotice::REQUEST_RAISED, $bell->data['kind']);
        $this->assertSame('Payroll question request from Sami Staff', $bell->data['title']);
        $this->assertSame(route('hr.requests.show', $request), $bell->data['url']);
        // HR has someone of its own, so the administrator is not told; nor is the person's manager.
        $this->assertSame(0, $this->admin->notifications()->count());
        $this->assertSame(0, $this->manager->notifications()->count());
    }

    public function test_an_it_request_goes_to_the_administrators_and_hr_does_not_see_it(): void
    {
        $this->raise($this->person, 'it_access_or_equipment', 'Laptop will not start', 'Black screen since this morning.');

        $request = HrRequest::query()->sole();
        $this->assertSame(HrRequest::QUEUE_IT, $request->queue);
        // Four office hours from 10:00, and two working days.
        $this->assertSame('2027-02-02 10:00:00', $request->first_response_due_at->toDateTimeString());
        $this->assertSame('2027-02-04 14:00:00', $request->resolution_due_at->toDateTimeString());
        $this->assertSame(HrNotice::REQUEST_RAISED, $this->admin->unreadNotifications()->sole()->data['kind']);
        $this->assertSame(0, $this->hr->notifications()->count());

        $this->actingAsStaff($this->hr)->get(route('hr.requests.show', $request))->assertForbidden();
        $this->actingAsStaff($this->hr)->get(route('hr.requests.index'))->assertOk()->assertDontSee('Laptop will not start');
        $this->actingAsStaff($this->admin)->get(route('hr.requests.show', $request))->assertOk()->assertSee('Black screen since this morning.');
        $this->actingAsStaff($this->admin)->get(route('hr.requests.index'))->assertOk()->assertSee('Laptop will not start');
    }

    public function test_the_thread_tells_the_other_side_and_internal_notes_stay_with_the_handlers(): void
    {
        $this->raise($this->person, 'leave_question', 'Carry over', 'Can I carry five days into next year?');
        $request = HrRequest::query()->sole();

        $this->travelTo(CarbonImmutable::parse('2027-02-02 08:00:00', 'UTC'));
        $this->reply($this->hr, $request, ['body' => 'Policy says three days, checking with the CEO.', 'internal' => '1'])
            ->assertSessionHas('hr_status', 'Internal note added. Sami Staff does not see it.');
        $request->refresh();
        $this->assertNull($request->first_responded_at);
        $this->assertSame(0, $this->person->notifications()->count());

        $this->reply($this->hr, $request, ['body' => 'Yes, up to five days this year.'])->assertSessionHas('hr_status', 'Reply sent.');
        $request->refresh();
        $this->assertSame('2027-02-02 08:00:00', $request->first_responded_at->toDateTimeString());
        $this->assertSame([HrRequest::IN_PROGRESS, $this->hr->id], [$request->status, $request->assignee_id]);
        $bell = $this->person->unreadNotifications()->sole();
        $this->assertSame([HrNotice::REQUEST_REPLY, 'HR replied to your request'], [$bell->data['kind'], $bell->data['title']]);
        $this->assertStringNotContainsString('five days', (string) DB::table('hr_request_replies')->orderByDesc('id')->value('body'));

        $this->actingAsStaff($this->person)->get(route('hr.requests.show', $request))->assertOk()
            ->assertSee('Yes, up to five days this year.')
            ->assertDontSee('checking with the CEO')
            ->assertDontSee('Internal note');
        $this->actingAsStaff($this->hr)->get(route('hr.requests.show', $request))->assertOk()
            ->assertSee('checking with the CEO')
            ->assertSee('Internal note');

        // The person cannot write an internal note: what they send is an ordinary reply, and the assignee is told.
        $this->hr->notifications()->delete();
        $this->reply($this->person, $request, ['body' => 'Thank you.', 'internal' => '1']);
        $this->assertFalse(HrRequestReply::query()->latest('id')->first()->internal);
        $this->assertSame('Sami Staff replied on request '.str_pad((string) $request->id, 4, '0', STR_PAD_LEFT), $this->hr->unreadNotifications()->sole()->data['title']);

        // Resolving tells the person with its own kind of notice.
        $this->person->notifications()->delete();
        $this->reply($this->hr, $request, ['body' => 'Noted on your file.', 'status' => 'resolved'])->assertSessionHas('hr_status', 'Reply sent and the request is resolved.');
        $this->assertSame(HrRequest::RESOLVED, $request->fresh()->status);
        $this->assertSame(HrNotice::REQUEST_RESOLVED, $this->person->unreadNotifications()->sole()->data['kind']);
    }

    public function test_a_reply_from_the_person_who_asked_reaches_the_handlers_whatever_status_is_sent(): void
    {
        $this->raise($this->person, 'leave_question', 'Carry over', 'Can I carry five days into next year?');
        $request = HrRequest::query()->sole();
        $before = $this->hr->notifications()->count();

        $this->reply($this->person, $request, ['body' => 'Any news?', 'status' => HrRequest::RESOLVED])->assertSessionHas('hr_status');

        $this->assertSame(HrRequest::OPEN, $request->fresh()->status);
        $this->assertSame($before + 1, $this->hr->notifications()->count());
    }

    public function test_a_confidential_request_is_seen_only_by_the_person_and_hr(): void
    {
        $this->raise($this->person, 'complaint_or_concern', 'About my manager', 'She shouts in meetings.');
        $request = HrRequest::query()->sole();
        $this->assertTrue($request->confidential);

        $bell = $this->hr->unreadNotifications()->sole();
        $this->assertStringNotContainsString('About my manager', $bell->data['title'].$bell->data['body']);

        foreach ([$this->manager, $this->other] as $outsider) {
            $this->actingAsStaff($outsider)->get(route('hr.requests.show', $request))->assertForbidden();
            $this->reply($outsider, $request, ['body' => 'Let me in'])->assertForbidden();
            $this->actingAsStaff($outsider)->get(route('hr.requests.index'))->assertOk()->assertDontSee('About my manager');
        }
        $this->assertSame(0, HrRequestReply::query()->count());

        $this->actingAsStaff($this->person)->get(route('hr.requests.show', $request))->assertOk()->assertSee('She shouts in meetings.');
        $this->actingAsStaff($this->hr)->get(route('hr.requests.show', $request))->assertOk()->assertSee('She shouts in meetings.');
        $this->actingAsStaff($this->hr)->get(route('hr.requests.index'))->assertOk()->assertSee('About my manager')->assertSee('Confidential');
    }

    public function test_a_manager_does_not_see_an_ordinary_request_of_their_report(): void
    {
        $request = HrRequest::factory()->create(['user_id' => $this->person->id, 'subject' => 'Salary advance']);

        $this->actingAsStaff($this->manager)->get(route('hr.requests.show', $request))->assertForbidden();
        $this->actingAsStaff($this->manager)->get(route('hr.requests.index'))->assertOk()->assertDontSee('Salary advance')->assertDontSee('Requests to handle');
    }

    public function test_time_spent_waiting_for_the_person_is_not_counted(): void
    {
        $this->raise($this->person, 'payroll_question', 'Bank change', 'Please pay into my new account.');
        $request = HrRequest::query()->sole();

        // Tuesday 12:00: HR asks for a document. 33 office hours are left until Friday 18:00.
        $this->travelTo(CarbonImmutable::parse('2027-02-02 08:00:00', 'UTC'));
        $this->reply($this->hr, $request, ['body' => 'Send the bank letter please.', 'status' => 'waiting']);
        $request->refresh();
        $this->assertSame(HrRequest::WAITING, $request->status);
        $this->assertSame('2027-02-02 08:00:00', $request->clock_stopped_at->toDateTimeString());
        $this->assertSame('Your request is waiting for you', $this->person->unreadNotifications()->sole()->data['title']);

        // The following Monday the original target is long gone, yet nothing is late while it waits.
        $this->travelTo(CarbonImmutable::parse('2027-02-08 08:00:00', 'UTC'));
        $this->artisan('hr:request-escalations')->assertSuccessful();
        $this->assertSame(0, $this->hr->notifications()->where('data->kind', HrNotice::REQUEST_LATE)->count());
        // The bell in the page header quotes the subject, so it is emptied before the queue is read.
        $this->hr->notifications()->delete();
        $this->actingAsStaff($this->hr)->get(route('hr.requests.index', ['late' => 1]))->assertOk()->assertDontSee('Bank change');
        $this->actingAsStaff($this->hr)->get(route('hr.requests.index'))->assertOk()->assertSee('Bank change')->assertSee('Clock stopped while waiting for the person');

        // The person answers on Monday 12:00: the 33 hours run from there, to Thursday 18:00.
        $this->reply($this->person, $request, ['body' => 'Attached to my file.']);
        $request->refresh();
        $this->assertSame(HrRequest::IN_PROGRESS, $request->status);
        $this->assertNull($request->clock_stopped_at);
        $this->assertSame('2027-02-11 14:00:00', $request->resolution_due_at->toDateTimeString());
    }

    public function test_each_missed_target_is_escalated_once_to_the_handlers(): void
    {
        $this->raise($this->person, 'payroll_question', 'Overtime', 'Not paid for January.');
        $request = HrRequest::query()->sole();
        $this->hr->notifications()->delete();
        $late = fn (): int => $this->hr->notifications()->where('data->kind', HrNotice::REQUEST_LATE)->count();

        $this->artisan('hr:request-escalations')->assertSuccessful();
        $this->assertSame(0, $late());

        // Wednesday 10:00: the first reply was due on Tuesday at 18:00.
        $this->travelTo(CarbonImmutable::parse('2027-02-03 06:00:00', 'UTC'));
        $this->artisan('hr:request-escalations')->assertSuccessful();
        $this->artisan('hr:request-escalations')->assertSuccessful();
        $this->assertSame(1, $late());
        $this->assertSame('No first reply yet on request '.str_pad((string) $request->id, 4, '0', STR_PAD_LEFT), $this->hr->notifications()->first()->data['title']);
        $this->assertNotNull($request->fresh()->response_escalated_at);
        $this->assertNull($request->fresh()->resolution_escalated_at);
        $this->assertSame(0, $this->person->notifications()->count());
        $this->actingAsStaff($this->hr)->get(route('hr.requests.index', ['late' => 1]))->assertOk()->assertSee('Overtime')->assertSee('Late');

        // The following Monday the resolution target (Friday 18:00) has gone too.
        $this->travelTo(CarbonImmutable::parse('2027-02-08 06:00:00', 'UTC'));
        $this->artisan('hr:request-escalations')->assertSuccessful();
        $this->artisan('hr:request-escalations')->assertSuccessful();
        $this->assertSame(2, $late());
        $this->assertNotNull($request->fresh()->resolution_escalated_at);
    }

    public function test_the_person_reopens_within_seven_days_and_not_after(): void
    {
        $request = HrRequest::factory()->create(['user_id' => $this->person->id, 'subject' => 'Insurance card', 'assignee_id' => $this->hr->id, 'status' => HrRequest::IN_PROGRESS]);
        $reopen = fn (User $user): TestResponse => $this->actingAsStaff($user)->post(route('hr.requests.reopen', $request));

        $reopen($this->person)->assertSessionHas('hr_error', 'Only a resolved request can be reopened.');
        $this->setStatus($this->hr, $request, 'resolved')->assertSessionHas('hr_status');
        $this->assertSame(HrRequest::RESOLVED, $request->fresh()->status);

        $reopen($this->other)->assertForbidden();
        $reopen($this->hr)->assertSessionHas('hr_error', 'Only the person who raised the request reopens it.');
        $this->actingAsStaff($this->person)->get(route('hr.requests.show', $request))->assertOk()->assertSee('Not sorted yet: reopen');

        $this->travel(6)->days();
        $this->hr->notifications()->delete();
        $reopen($this->person)->assertSessionHas('hr_status');
        $this->assertSame(HrRequest::IN_PROGRESS, $request->fresh()->status);
        $this->assertNull($request->fresh()->resolved_at);
        $this->assertStringStartsWith('Sami Staff reopened request', $this->hr->unreadNotifications()->sole()->data['title']);

        $this->setStatus($this->hr, $request, 'resolved');
        $this->travel(8)->days();
        $reopen($this->person)->assertSessionHas('hr_error');
        $this->assertSame(HrRequest::RESOLVED, $request->fresh()->status);
        $this->actingAsStaff($this->person)->get(route('hr.requests.show', $request))->assertOk()->assertDontSee('Not sorted yet: reopen');

        // The hourly run closes what can no longer be reopened, and a closed request takes no more replies.
        $this->artisan('hr:request-escalations')->assertSuccessful();
        $this->assertSame(HrRequest::CLOSED, $request->fresh()->status);
        $this->reply($this->person, $request, ['body' => 'Still broken'])->assertSessionHas('hr_error');
        $this->setStatus($this->hr, $request, 'open')->assertSessionHas('hr_error', 'This request is closed and cannot be changed.');
    }

    public function test_only_handlers_assign_and_change_status_and_never_on_their_own_request(): void
    {
        $secondHr = User::factory()->role(Role::HumanResources)->create(['name' => 'Huda HR']);
        $request = HrRequest::factory()->create(['user_id' => $this->person->id]);
        $assign = fn (User $user, HrRequest $on, ?int $to): TestResponse => $this->actingAsStaff($user)->put(route('hr.requests.assign', $on), ['assignee' => $to]);

        $this->setStatus($this->person, $request, 'resolved')->assertSessionHas('hr_error', 'Someone else handles a request you raised yourself.');
        $assign($this->person, $request, $this->person->id)->assertSessionHas('hr_error');
        $this->setStatus($this->other, $request, 'resolved')->assertForbidden();
        $assign($this->other, $request, $this->other->id)->assertForbidden();
        $this->assertSame([HrRequest::OPEN, null], [$request->fresh()->status, $request->fresh()->assignee_id]);

        $assign($this->hr, $request, $this->other->id)->assertSessionHas('hr_error', 'Omar Other does not handle these requests.');
        $assign($this->hr, $request, $this->hr->id)->assertSessionHas('hr_status', 'The request is yours.');
        $assign($this->hr, $request, $secondHr->id)->assertSessionHas('hr_status');
        $this->assertSame($secondHr->id, $request->fresh()->assignee_id);
        $this->assertSame('Request '.str_pad((string) $request->id, 4, '0', STR_PAD_LEFT).' was given to you by Hana HR', $secondHr->unreadNotifications()->sole()->data['title']);

        // HR's own request: the other HR person is told, and the one who raised it cannot work it.
        $this->raise($this->hr, 'other', 'My own contract', 'Please send me a copy.');
        $own = HrRequest::query()->latest('id')->first();
        $this->assertSame(1, $secondHr->notifications()->where('data->kind', HrNotice::REQUEST_RAISED)->where('data->url', route('hr.requests.show', $own))->count());
        $this->setStatus($this->hr, $own, 'resolved')->assertSessionHas('hr_error');
        $assign($secondHr, $own, $this->hr->id)->assertSessionHas('hr_error');
        $this->actingAsStaff($this->hr)->get(route('hr.requests.show', $own))->assertOk()->assertDontSee('Change status');
    }

    public function test_the_only_hr_person_s_own_request_falls_back_to_the_administrators(): void
    {
        $this->raise($this->hr, 'other', 'My own contract', 'Please send me a copy.');

        $this->assertSame(HrNotice::REQUEST_RAISED, $this->admin->unreadNotifications()->sole()->data['kind']);
        $this->assertSame(0, $this->hr->notifications()->count());
    }

    public function test_a_request_needs_a_listed_category_a_subject_and_details(): void
    {
        $this->raise($this->person, 'payroll_question', '', 'x')->assertSessionHasErrors('subject');
        $this->raise($this->person, 'payroll_question', 'x', '')->assertSessionHasErrors('details');
        $this->raise($this->person, 'made_up', 'x', 'y')->assertSessionHas('hr_error', 'Choose one of the listed categories.');
        $this->assertSame(0, HrRequest::query()->count());
    }

    public function test_hr_edits_the_categories_and_staff_cannot(): void
    {
        $save = fn (User $user, array $rows): TestResponse => $this->actingAsStaff($user)->put(route('hr.requests.categories'), ['categories' => $rows]);
        $rows = [
            ['key' => 'payroll_question', 'label' => 'Pay and payslips', 'handler' => 'hr', 'response_hours' => 2, 'resolution_days' => 1],
            ['key' => '', 'label' => 'Harassment', 'handler' => 'it', 'response_hours' => 1, 'resolution_days' => 2, 'confidential' => '1'],
            ['key' => '', 'label' => '', 'handler' => 'hr'],
        ];

        $save($this->person, $rows)->assertForbidden();
        $save($this->hr, [['key' => '', 'label' => '']])->assertSessionHas('hr_error', 'Keep at least one category, or people cannot raise a request.');
        $save($this->hr, [['label' => 'Same'], ['label' => 'Same']])->assertSessionHas('hr_error');
        $this->assertNull(app(SettingsStore::class)->get(RequestCategories::SETTING));

        $save($this->hr, $rows)->assertSessionHas('hr_status');
        $saved = app(RequestCategories::class)->all();
        $this->assertSame(['payroll_question', 'harassment'], array_column($saved, 'key'));
        // A confidential category never leaves HR, whatever was picked.
        $this->assertSame(['handler' => 'hr', 'confidential' => true], ['handler' => $saved[1]['handler'], 'confidential' => $saved[1]['confidential']]);

        $this->raise($this->person, 'payroll_question', 'Payslip', 'Missing.');
        $request = HrRequest::query()->sole();
        $this->assertSame(['Pay and payslips', 2, 1], [$request->category_label, $request->response_hours, $request->resolution_days]);
        $this->assertSame('2027-02-02 08:00:00', $request->first_response_due_at->toDateTimeString());
        $this->raise($this->person, 'leave_question', 'Gone', 'This category was removed.')->assertSessionHas('hr_error');
    }

    public function test_the_page_shows_a_person_their_requests_and_a_handler_the_queue_with_its_month(): void
    {
        $this->actingAsStaff($this->person)->get(route('hr.requests.index'))->assertOk()
            ->assertSee('Raise a request')
            ->assertSee('Complaint or concern (confidential, HR only)')
            ->assertSee('You have not raised a request yet.')
            ->assertDontSee('Requests to handle')
            ->assertDontSee('Categories and service targets');

        $this->raise($this->person, 'payroll_question', 'Payslip copy', 'Need it for the bank.');
        $mine = HrRequest::query()->sole();
        HrRequest::factory()->create(['user_id' => $this->other->id, 'subject' => 'Visa renewal', 'category' => 'visa_or_immigration', 'category_label' => 'Visa or immigration']);

        // Two office hours later HR replies and resolves it.
        $this->travelTo(CarbonImmutable::parse('2027-02-02 08:00:00', 'UTC'));
        $this->reply($this->hr, $mine, ['body' => 'Sent to your email.', 'status' => 'resolved']);

        $this->actingAsStaff($this->person)->get(route('hr.requests.index'))->assertOk()
            ->assertSee('My requests (1)')->assertSee('Payslip copy')->assertSee('Resolved on time')->assertDontSee('Visa renewal');

        $this->hr->notifications()->delete();
        $this->actingAsStaff($this->hr)->get(route('hr.requests.index'))->assertOk()
            ->assertSee('Requests to handle (1)')->assertSee('Visa renewal')->assertDontSee('Payslip copy')
            ->assertSee('February 2027: 2 raised, 1 resolved', false)
            ->assertSee('100% resolved on time')
            ->assertSee('median first reply in 2 working hours')
            ->assertSee('Categories and service targets');

        $queue = fn (array $filters): TestResponse => $this->actingAsStaff($this->hr)->get(route('hr.requests.index', $filters))->assertOk();
        $queue(['status' => 'resolved'])->assertSee('Payslip copy')->assertDontSee('Visa renewal');
        $queue(['status' => 'all'])->assertSee('Requests to handle (2)');
        $queue(['category' => 'visa_or_immigration'])->assertSee('Visa renewal');
        $queue(['category' => 'leave_question'])->assertSee('No request matches.');
        $queue(['assigned' => 'unassigned'])->assertSee('Visa renewal');
        $queue(['assigned' => 'mine'])->assertSee('No request matches.');
        $queue(['late' => 1])->assertSee('No request matches.');
    }

    private function raise(User $user, string $category, string $subject, string $details): TestResponse
    {
        return $this->actingAsStaff($user)->post(route('hr.requests.store'), ['category' => $category, 'subject' => $subject, 'details' => $details]);
    }

    /** @param  array<string, string>  $data */
    private function reply(User $user, HrRequest $request, array $data): TestResponse
    {
        return $this->actingAsStaff($user)->post(route('hr.requests.reply', $request), $data);
    }

    private function setStatus(User $user, HrRequest $request, string $status): TestResponse
    {
        return $this->actingAsStaff($user)->put(route('hr.requests.status', $request), ['status' => $status]);
    }
}
