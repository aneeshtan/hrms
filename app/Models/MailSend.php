<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * One email HRMS handed to a mail server (see App\Mail\MailSendLog): who it left as, who it was for, what
 * kind of message it was and whether the server took it. Written by the system, never edited by hand.
 */
class MailSend extends Model
{
    use MassPrunable;

    public $timestamps = false;

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['attempted_at' => 'datetime', 'recipient_count' => 'integer'];
    }

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return static::query()->where('attempted_at', '<', now()->subDays(max(1, (int) config('hr.retention.mail_send_days', 90))));
    }
}
