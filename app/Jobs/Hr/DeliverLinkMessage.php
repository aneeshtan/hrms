<?php

namespace App\Jobs\Hr;

use App\Demo\HrmsDemo;
use App\Hr\Integrations\WebhookEvents;
use App\Hr\Links\LinkCallFailed;
use App\Hr\Links\LinkClient;
use App\Models\HrLink;
use App\Models\HrLinkOutbox;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Sends one waiting message to the other install of a link (App\Hr\Links\LinkOutbox), signed. A 2xx answer delivers
 * it. Anything else waits and is tried again, up to MAX_ATTEMPTS with growing waits; then it has failed and shows so
 * on the link's page. A notice is still sent after the link ended here (the other side must hear of the end); nothing
 * else is. It never throws, so it never fails the HR action that queued it, and it sends nothing from the demo.
 */
class DeliverLinkMessage implements ShouldQueue
{
    use Queueable;

    public const MAX_ATTEMPTS = 8;

    /** Seconds to wait after each failed attempt. */
    public const BACKOFF = [60, 300, 900, 3600, 10800, 21600, 43200];

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public readonly int $messageId)
    {
        $this->onQueue(WebhookEvents::QUEUE);
    }

    public function handle(LinkClient $client): void
    {
        try {
            $this->attempt($client);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function attempt(LinkClient $client): void
    {
        $message = HrLinkOutbox::query()->with('link')->find($this->messageId);
        $link = $message?->link;

        if ($message === null || $link === null || $message->status !== HrLinkOutbox::PENDING || HrmsDemo::active()) {
            return;
        }

        if ($message->next_attempt_at !== null && $message->next_attempt_at->isFuture()) {
            return;
        }

        if ($message->kind !== 'notice' && ! $link->isConnected()) {
            if ($link->isEnded()) {
                $message->forceFill(['status' => HrLinkOutbox::FAILED, 'last_error' => 'The link has ended.'])->save();
            }

            return;
        }

        $message->forceFill(['attempts' => $message->attempts + 1])->save();

        try {
            $client->call($link, $message->kind, $message->payload);
        } catch (LinkCallFailed $failed) {
            $this->failed($message, $link, $failed->getMessage());

            return;
        }

        $message->forceFill(['status' => HrLinkOutbox::DELIVERED, 'delivered_at' => now(), 'last_error' => null, 'next_attempt_at' => null])->save();
        $link->forceFill(['last_contact_at' => now()])->save();
    }

    private function failed(HrLinkOutbox $message, HrLink $link, string $error): void
    {
        $final = $message->attempts >= self::MAX_ATTEMPTS;
        $wait = self::BACKOFF[max(0, $message->attempts - 1)] ?? self::BACKOFF[count(self::BACKOFF) - 1];

        $message->forceFill([
            'status' => $final ? HrLinkOutbox::FAILED : HrLinkOutbox::PENDING,
            'last_error' => mb_substr($error, 0, 300),
            'next_attempt_at' => $final ? null : now()->addSeconds($wait),
        ])->save();
        $link->forceFill(['last_error' => mb_substr($error, 0, 300)])->save();
    }
}
