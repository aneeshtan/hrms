<?php

namespace App\Console\Commands;

use App\Demo\HrmsDemo;
use App\Hr\Links\LinkOutbox;
use App\Http\Middleware\AuthenticateHrLink;
use App\Jobs\Hr\SyncLinkedInstall;
use App\Models\HrLink;
use Illuminate\Console\Command;

class SyncHrLinks extends Command
{
    protected $signature = 'hr:links-sync {--full : Send everything, and let the head office remove what is no longer here}';

    protected $description = 'Queue the sync of each connected subsidiary link to its head office, retry waiting link messages and forget old request ids';

    public function handle(LinkOutbox $outbox): int
    {
        if (HrmsDemo::active()) {
            $this->info('Nothing is sent from the demo.');

            return self::SUCCESS;
        }

        $links = HrLink::query()->where('side', HrLink::SUBSIDIARY)->where('status', HrLink::CONNECTED)->pluck('id');

        foreach ($links as $id) {
            SyncLinkedInstall::dispatch((int) $id, (bool) $this->option('full'));
        }

        $retried = $outbox->retryDue();
        $forgotten = AuthenticateHrLink::pruneNonces();
        $this->info($links->count().' '.($links->count() === 1 ? 'link' : 'links').' queued, '.$retried.' waiting '.($retried === 1 ? 'message' : 'messages').' retried, '.$forgotten.' old request ids forgotten.');

        return self::SUCCESS;
    }
}
