<?php

namespace App\Jobs\Hr;

use App\Hr\Integrations\WebhookEvents;
use App\Hr\Links\LinkSync;
use App\Models\HrLink;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Runs one sync from a subsidiary to its head office in the background (App\Hr\Links\LinkSync), on the HR queue the
 * app already works. One at a time per link. A failed sync is in the link's log and is simply run again by the
 * next scheduled run, which sends the same changes again. It never throws.
 */
class SyncLinkedInstall implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public int $uniqueFor = 1800;

    public function __construct(public readonly int $linkId, public readonly bool $full = false)
    {
        $this->onQueue(WebhookEvents::QUEUE);
    }

    public function uniqueId(): string
    {
        return 'hr-link-sync-'.$this->linkId.($this->full ? '-full' : '');
    }

    public function handle(LinkSync $sync): void
    {
        try {
            $link = HrLink::query()->find($this->linkId);

            if ($link !== null) {
                $sync->run($link, $this->full);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
