<?php

namespace App\Mail;

use App\Branding\Branding;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * The only outbound message that is allowed: a notice to one staff member, from the brand's no-reply address
 * (noreply@example.com unless hr.brand.mail_from_address is set), with a link to the
 * page where they act. The sender is the brand's (App\Branding\Branding), read when each message is made and checked;
 * a message from any other address is still refused (AppServiceProvider). The address is set in config only
 * (hr.brand.mail_from_address), never on a page.
 */
final class StaffActionMail
{
    /** The sender of the default brand. */
    public const ADDRESS = 'noreply@example.com';

    /** The header that marks a staff notice. */
    public const HEADER = 'X-Staff-Notice';

    /** The address staff notices are sent from now. */
    public static function fromAddress(): string
    {
        return app(Branding::class)->mailFromAddress();
    }

    /** The sender's name staff notices carry now. */
    public static function fromName(): string
    {
        return app(Branding::class)->mailFromName();
    }

    /** The header that marks a staff notice. */
    public static function header(): string
    {
        return self::HEADER;
    }

    public static function allows(Email $message): bool
    {
        $header = $message->getHeaders()->get(self::header());
        $from = $message->getFrom();

        return $header !== null
            && trim($header->getBodyAsString()) === '1'
            && count($from) === 1
            && strcasecmp($from[0]->getAddress(), self::fromAddress()) === 0;
    }

    public static function apply(MailMessage $message): MailMessage
    {
        $header = self::header();

        return $message
            ->from(self::fromAddress(), self::fromName())
            ->withSymfonyMessage(function (Email $email) use ($header): void {
                $email->getHeaders()->addTextHeader($header, '1');
            });
    }

    /**
     * In a page request the notices go out once the response has been sent, so whoever logged or priced something does
     * not wait while the mail server is spoken to, once per recipient. Commands send at once, as before.
     *
     * @param  iterable<User>  $recipients
     */
    public static function notify(iterable $recipients, Notification $notification): void
    {
        $recipients = is_array($recipients) ? $recipients : iterator_to_array($recipients, false);

        if (self::sendsAfterResponse()) {
            defer(fn () => self::send($recipients, $notification))->always();

            return;
        }

        self::send($recipients, $notification);
    }

    private static function sendsAfterResponse(): bool
    {
        return (bool) config('hr.staff_notices.after_response') && (! app()->runningInConsole() || app()->runningUnitTests());
    }

    /** @param  list<User>  $recipients */
    private static function send(array $recipients, Notification $notification): void
    {
        foreach ($recipients as $recipient) {
            if (! $recipient->is_active) {
                continue;
            }

            try {
                $recipient->notify(clone $notification);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }
}
