<?php

namespace App\Hr\Links;

use App\Jobs\Hr\DeliverLinkMessage;
use App\Models\HrLink;
use App\Models\HrLinkOutbox;

/**
 * Messages to the other install of a link that must not be lost (a transfer offer or its answer, a pause, an end, a
 * request to erase). Each is saved first, in the same transaction as the change that caused it, and then sent in the
 * background (DeliverLinkMessage), tried again with growing waits until it is delivered. Nothing waits on the other
 * install.
 */
class LinkOutbox
{
    public const KINDS = ['notice', 'transfer'];

    /** @param  array<string, mixed>  $payload */
    public function queue(HrLink $link, string $kind, array $payload): HrLinkOutbox
    {
        $message = HrLinkOutbox::query()->create(['link_id' => $link->id, 'kind' => $kind, 'payload' => $payload]);
        DeliverLinkMessage::dispatch($message->id)->afterCommit();

        return $message;
    }

    /**
     * Sends again the messages whose wait is over. The scheduled sync calls it.
     *
     * @return int How many were sent on their way.
     */
    public function retryDue(): int
    {
        $due = HrLinkOutbox::query()->where('status', HrLinkOutbox::PENDING)
            ->where(fn ($query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->where('created_at', '<=', now()->subMinute())
            ->orderBy('id')->limit(200)->pluck('id');

        foreach ($due as $id) {
            DeliverLinkMessage::dispatch((int) $id);
        }

        return $due->count();
    }
}
