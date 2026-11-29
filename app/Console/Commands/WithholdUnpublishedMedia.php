<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\MediaVisibilityService;
use Illuminate\Console\Command;

/**
 * Put every picture and video file on the disk its record's status calls for: the withheld
 * disk for drafts and the trash, the public disk for published records (App\Constants\WithheldMedia).
 * Run once after deploying; saving, publishing, unpublishing, trashing or restoring a record
 * keeps it so afterwards. Running it again changes nothing.
 */
class WithholdUnpublishedMedia extends Command
{
    protected $signature = 'media:withhold-unpublished
        {--dry-run : Only report what would change}';

    protected $description = 'Keep the pictures and video files of drafts and trashed records off the public disk';

    public function handle(MediaVisibilityService $visibility): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $result = $visibility->reconcile($dryRun);

        $this->info(sprintf('%s %d file(s) to the withheld disk (drafts and the trash).', $dryRun ? 'Would move' : 'Moved', $result['withheld']));
        $this->info(sprintf('%s %d file(s) back to the public disk (published records).', $dryRun ? 'Would move' : 'Moved', $result['published']));

        if ($result['leftovers'] > 0) {
            $this->info(sprintf('%s %d copy(ies) an earlier move left behind.', $dryRun ? 'Would delete' : 'Deleted', $result['leftovers']));
        }

        if ($result['regenerated'] > 0) {
            $this->info(sprintf('%s the missing thumbnails of %d file(s).', $dryRun ? 'Would remake' : 'Remade', $result['regenerated']));
        }

        if ($result['failed'] > 0) {
            // Reported to the log one by one; the next run tries them again.
            $this->error(sprintf('Could not move %d file(s); see the log. The next run tries again.', $result['failed']));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
