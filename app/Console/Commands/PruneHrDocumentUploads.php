<?php

namespace App\Console\Commands;

use App\Hr\DocumentUpload\BulkDocuments;
use Illuminate\Console\Command;

class PruneHrDocumentUploads extends Command
{
    protected $signature = 'hr:document-uploads:prune';

    protected $description = 'Delete bulk-uploaded staff document scans left unfiled for more than two days, with their files';

    public function handle(BulkDocuments $bulk): int
    {
        $pruned = $bulk->prune();
        $this->info($pruned.' staged scan'.($pruned === 1 ? '' : 's').' deleted.');

        return self::SUCCESS;
    }
}
