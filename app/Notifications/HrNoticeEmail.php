<?php

namespace App\Notifications;

use App\Mail\StaffNotice;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** The email copy of an HR notice (App\Hr\Notices\HrNoticeMail). The bell copy is the HrNotice itself. */
class HrNoticeEmail extends Notification
{
    public function __construct(public readonly StaffNotice $notice) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->notice->toMail($notifiable);
    }
}
