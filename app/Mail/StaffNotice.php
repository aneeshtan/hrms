<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * One staff email in the brand's layout: what happened, the facts needed to act, the note the other person left,
 * one button back into the app, and why this person received it. Always sent from the brand's no-reply address.
 */
final readonly class StaffNotice
{
    public const TONES = [
        'action' => 'Action needed',
        'info' => 'For your information',
        'success' => 'Approved',
        'alert' => 'Needs attention',
    ];

    /**
     * @param  array<string, string>  $details  Label => value rows shown in the facts table; empty values are left out.
     * @param  'action'|'info'|'success'|'alert'  $tone
     */
    public function __construct(
        public string $subject,
        public string $headline,
        public string $intro,
        public string $actionText,
        public string $actionUrl,
        public array $details = [],
        public string $note = '',
        public string $noteLabel = '',
        public string $reason = '',
        public string $tone = 'action',
    ) {}

    public function toMail(object $notifiable): MailMessage
    {
        $level = match ($this->tone) {
            'success' => 'success',
            'alert' => 'error',
            default => 'info',
        };

        return StaffActionMail::apply(
            (new MailMessage)
                ->level($level)
                ->subject($this->subject)
                ->action($this->actionText, self::absoluteUrl($this->actionUrl))
                ->markdown('emails.staff-notice', [
                    'eyebrow' => self::TONES[$this->tone] ?? self::TONES['action'],
                    'tone' => $this->tone,
                    'headline' => $this->headline,
                    'greeting' => $notifiable instanceof User && trim((string) $notifiable->name) !== ''
                        ? 'Hello '.trim((string) $notifiable->name).','
                        : 'Hello,',
                    'intro' => $this->intro,
                    'details' => array_filter($this->details, fn (mixed $value): bool => trim((string) $value) !== ''),
                    'note' => trim($this->note),
                    'noteLabel' => $this->noteLabel !== '' ? $this->noteLabel : 'Note',
                    'reason' => $this->reason,
                ])
        );
    }

    /** Stored notices keep app-relative paths; the email needs the full address of the live site. */
    public static function absoluteUrl(string $path): string
    {
        if (preg_match('#\Ahttps?://#', $path) === 1) {
            return $path;
        }

        $fragment = '';

        if (str_contains($path, '#')) {
            [$path, $fragment] = explode('#', $path, 2);
            $fragment = '#'.$fragment;
        }

        return url($path).$fragment;
    }
}
