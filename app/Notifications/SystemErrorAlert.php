<?php

namespace App\Notifications;

use App\Branding\Branding;
use App\Mail\StaffNotice;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells an administrator that the app hit an error it could not handle, with where it happened and who was
 * affected. Mailed only; it is not added to the notification bell.
 */
class SystemErrorAlert extends Notification
{
    /**
     * @param  array{error: string, message: string, location: string, context: string, user: string, environment: string, occurred_at: string, url: string}  $error
     */
    public function __construct(
        public readonly array $error,
        private readonly int $repeatAfterMinutes,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $where = $this->error['context'] !== '' ? $this->error['context'] : $this->error['location'];
        $product = app(Branding::class)->productName();

        return (new StaffNotice(
            subject: 'System error: '.$this->error['error'].' · '.$where,
            headline: $product.' hit an error',
            intro: 'Something failed that the app could not handle on its own. Someone may have seen an error page, or a background task may have stopped part way. The details below show where to look.',
            actionText: str_ends_with($this->error['url'], '/hr') ? 'Open '.$product : 'Open the page that failed',
            actionUrl: $this->error['url'],
            details: [
                'Error' => $this->error['error'],
                'Where' => $this->error['context'],
                'Code' => $this->error['location'],
                'User' => $this->error['user'],
                'When' => $this->error['occurred_at'],
                'Server' => $this->error['environment'],
            ],
            note: $this->error['message'],
            noteLabel: 'Error message',
            reason: 'You received this because you are a '.$product.' administrator. If the same error keeps happening you will be mailed again after '.$this->repeatAfterMinutes.' minutes, not for every occurrence. The full trace is in storage/logs/laravel.log.',
            tone: 'alert',
        ))->toMail($notifiable);
    }
}
