<?php

namespace Tests\Feature\Hr;

use App\Auth\Role;
use App\Hr\Notices\HrNoticeMail;
use App\Mail\StaffActionMail;
use App\Mail\StaffNotice;
use App\Models\User;
use App\Notifications\HrNotice;
use App\Notifications\HrNoticeEmail;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * HR notices by email: off until HR for the group turns them on; then a notice that reaches the bell is also emailed
 * as a staff notice, by kind, unless the person turned their own emails off.
 */
class EmailNoticesTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $hr;

    private User $person;

    protected function setUp(): void
    {
        parent::setUp();
        config(['hr.staff_notices.after_response' => false]);
        $this->hr = User::factory()->role(Role::HumanResources)->create(['name' => 'Hana HR']);
        $this->person = User::factory()->role(Role::Employee)->create(['name' => 'Sami Staff']);
    }

    public function test_nothing_is_emailed_until_hr_turns_email_notices_on(): void
    {
        $mail = app(HrNoticeMail::class);
        $this->assertSame(HrNoticeMail::OFF, $mail->mode());
        $this->assertFalse($mail->sendsTo($this->person, HrNotice::LEAVE_DECIDED));

        $this->actingAsStaff($this->person)->put(route('hr.notices.group'), ['mode' => 'all'])->assertForbidden();
        $this->assertSame(HrNoticeMail::OFF, $mail->mode());

        $this->actingAsStaff($this->hr)->put(route('hr.notices.group'), ['mode' => 'actions'])->assertSessionHas('hr_status');
        $this->assertSame(HrNoticeMail::ACTIONS, $mail->mode());
        $this->assertTrue($mail->sendsTo($this->person, HrNotice::LEAVE_DECIDED));
        $this->assertTrue($mail->sendsTo($this->person, HrNotice::TRAVEL_WAITING));
        $this->assertFalse($mail->sendsTo($this->person, HrNotice::THANKED), 'A thank-you is not something to act on.');

        $this->actingAsStaff($this->hr)->put(route('hr.notices.group'), ['mode' => 'all']);
        $this->assertTrue($mail->sendsTo($this->person, HrNotice::THANKED));
        $this->assertFalse($mail->sendsTo(User::factory()->role(Role::Employee)->create(['is_active' => false]), HrNotice::THANKED));
    }

    public function test_a_notice_in_the_bell_is_emailed_as_a_staff_notice_with_a_link_to_act(): void
    {
        app(HrNoticeMail::class)->saveMode(HrNoticeMail::ACTIONS, $this->hr);

        $this->person->notify(new HrNotice(HrNotice::LEAVE_DECIDED, 'Your leave is approved', '3 to 5 March 2027.', '/hr#my-leave'));

        $this->assertSame(1, $this->person->notifications()->count());
        $sent = app('mailer')->getSymfonyTransport()->messages();
        $this->assertCount(1, $sent);
        $message = $sent[0]->getOriginalMessage();
        $this->assertSame('Your leave is approved', $message->getSubject());
        $this->assertSame($this->person->email, $message->getTo()[0]->getAddress());
        $this->assertTrue(StaffActionMail::allows($message));
        $this->assertStringContainsString('3 to 5 March 2027.', $message->getHtmlBody());
        $this->assertStringContainsString(url('/hr').'#my-leave', $message->getHtmlBody());
        $this->assertStringContainsString('Email notices', $message->getHtmlBody());
    }

    public function test_markdown_typed_by_staff_stays_text_in_the_email_and_never_becomes_a_link_or_image(): void
    {
        app(HrNoticeMail::class)->saveMode(HrNoticeMail::ACTIONS, $this->hr);
        $payload = 'Payslip query [Review your payslip](https://evil.example/sso) ![x](https://evil.example/p.gif)';

        $this->person->notify(new HrNotice(HrNotice::LEAVE_DECIDED, 'Your leave is approved', $payload, '/hr#my-leave'));
        StaffActionMail::notify([$this->person], new HrNoticeEmail(new StaffNotice(
            subject: 'A note',
            headline: 'A note',
            intro: 'See the note.',
            actionText: 'Open',
            actionUrl: '/hr',
            note: $payload,
            noteLabel: 'Note',
        )));

        $sent = app('mailer')->getSymfonyTransport()->messages();
        $this->assertCount(2, $sent);

        foreach ($sent as $message) {
            $html = $message->getOriginalMessage()->getHtmlBody();
            $this->assertStringNotContainsString('href="https://evil.example', $html);
            $this->assertStringNotContainsString('src="https://evil.example', $html);
            $this->assertStringContainsString('[Review your payslip](https://evil.example/sso)', $html);
        }
    }

    public function test_a_person_turns_their_own_emails_off_and_keeps_the_bell(): void
    {
        app(HrNoticeMail::class)->saveMode(HrNoticeMail::ALL, $this->hr);

        $this->actingAsStaff($this->person)->get(route('hr.notices.edit'))->assertOk()->assertSee('Your emails')->assertDontSee('What is sent by email');
        $this->actingAsStaff($this->hr)->get(route('hr.notices.edit'))->assertOk()->assertSee('What is sent by email')->assertSee('Send me a test');

        $this->actingAsStaff($this->person)->put(route('hr.notices.update'), ['wants' => '0'])->assertSessionHas('hr_status');
        $this->person->notify(new HrNotice(HrNotice::LEAVE_DECIDED, 'Your leave is approved', '', '/hr'));

        $this->assertSame(1, $this->person->notifications()->count());
        $this->assertCount(0, app('mailer')->getSymfonyTransport()->messages());

        $this->actingAsStaff($this->person)->put(route('hr.notices.update'), ['wants' => '1']);
        $this->person->notify(new HrNotice(HrNotice::LEAVE_DECIDED, 'Your leave is approved', '', '/hr'));
        $this->assertCount(1, app('mailer')->getSymfonyTransport()->messages());
    }

    public function test_the_test_message_goes_only_to_the_person_who_asked(): void
    {
        Notification::fake();

        $this->actingAsStaff($this->hr)->post(route('hr.notices.test'))->assertSessionHas('hr_status');

        Notification::assertSentTo($this->hr, HrNoticeEmail::class);
        Notification::assertNotSentTo($this->person, HrNoticeEmail::class);
    }

    public function test_a_mail_server_that_fails_does_not_fail_the_hr_notice(): void
    {
        app(HrNoticeMail::class)->saveMode(HrNoticeMail::ALL, $this->hr);
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1, 'mail.mailers.smtp.timeout' => 1]);
        app()->forgetInstance('mail.manager');
        app()->forgetInstance('mailer');

        $this->person->notify(new HrNotice(HrNotice::LEAVE_DECIDED, 'Your leave is approved', '', '/hr'));

        $this->assertSame(1, $this->person->notifications()->count());
    }
}
