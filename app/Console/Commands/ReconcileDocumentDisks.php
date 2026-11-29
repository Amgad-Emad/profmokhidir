<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\DocumentDeliveryService;
use Illuminate\Console\Command;

/**
 * Move every publication and teaching file onto the private disk (so no
 * /storage address reaches it) and, with --make-pdfs-view-only, switch every
 * PDF to "read on this site". Run once after deploying the on-site reader;
 * running it again changes nothing.
 */
class ReconcileDocumentDisks extends Command
{
    protected $signature = 'documents:reconcile-disks
        {--make-pdfs-view-only : Also switch every PDF of a publication or teaching material to "read on this site"}
        {--dry-run : Only report what would change}';

    protected $description = 'Keep publication and teaching files on the private disk, and optionally make their PDFs read-on-site only';

    public function handle(DocumentDeliveryService $documents): int
    {
        $result = $documents->reconcile((bool) $this->option('make-pdfs-view-only'), (bool) $this->option('dry-run'));
        $prefix = $this->option('dry-run') ? 'Would move' : 'Moved';

        $this->info(sprintf('%s %d file(s) to the private disk.', $prefix, $result['moved']));

        if ($result['orphans'] > 0) {
            $this->warn(sprintf('%d document file(s) belong to no record any more and were left where they are; remove them from the media library.', $result['orphans']));
        }

        if ($this->option('make-pdfs-view-only')) {
            $this->info(sprintf('%s %d PDF(s) to read on this site; %d other file(s) stay downloadable.', $this->option('dry-run') ? 'Would switch' : 'Switched', $result['switched'], $result['kept']));
        }

        return self::SUCCESS;
    }
}
