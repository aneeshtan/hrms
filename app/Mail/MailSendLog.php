<?php

namespace App\Mail;

use App\Models\MailSend;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * Keeps a row for every email handed to a mail server, so the sending behind a mailbox's limit can be counted: who it
 * left as, who it was for, what kind of message it was, and whether the server took it.
 *
 * A row is written as "sending" when the message is allowed out and becomes "sent" when the server accepts it. One the
 * server refuses becomes "failed" with the server's answer, which is where a rate limit shows. Emails are sent one at
 * a time, so the row still open is always the message being sent. Keeping the log never stops or fails an email.
 */
final class MailSendLog
{
    public const SENDING = 'sending';

    public const SENT = 'sent';

    public const FAILED = 'failed';

    private ?int $open = null;

    /**
     * @param  array<string, mixed>  $data  The data the mailer passes with the message; a notification names its class here.
     */
    public function attempted(Email $message, array $data = []): void
    {
        try {
            $this->close(self::FAILED);

            $recipients = array_values(array_unique(array_map(
                fn (Address $address): string => Str::lower($address->getAddress()),
                [...$message->getTo(), ...$message->getCc(), ...$message->getBcc()],
            )));
            $from = $message->getFrom()[0] ?? null;

            $this->open = (int) MailSend::query()->insertGetId([
                'status' => self::SENDING,
                'from_address' => Str::limit(Str::lower($from?->getAddress() ?? ''), 191, ''),
                'recipient' => Str::limit($recipients[0] ?? '', 191, ''),
                'recipient_count' => max(1, count($recipients)),
                'kind' => $this->kind($message, $data),
                'subject' => Str::limit((string) $message->getSubject(), 188),
                'attempted_at' => now(),
            ]);
        } catch (Throwable) {
            $this->open = null;
        }
    }

    public function sent(): void
    {
        try {
            $this->close(self::SENT);
        } catch (Throwable) {
            $this->open = null;
        }
    }

    public function failed(Throwable $exception): void
    {
        try {
            $this->close(self::FAILED, Str::limit(trim((string) preg_replace('/\s+/', ' ', $exception->getMessage())), 497));
        } catch (Throwable) {
            $this->open = null;
        }
    }

    private function close(string $status, ?string $error = null): void
    {
        if ($this->open === null) {
            return;
        }

        $id = $this->open;
        $this->open = null;

        MailSend::query()->whereKey($id)->update(['status' => $status, 'error' => $error]);
    }

    /** @param  array<string, mixed>  $data */
    private function kind(Email $message, array $data): ?string
    {
        $notification = $data['__laravel_notification'] ?? null;

        if (is_string($notification) && $notification !== '') {
            return Str::limit(class_basename($notification), 191, '');
        }

        return null;
    }
}
