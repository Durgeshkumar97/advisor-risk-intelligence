<?php

namespace App\Console\Commands;

use App\Support\PortfolioTempFiles;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * CleanupOrphanedZipTempDirs
 *
 * ProcessPortfolioFile::handleZipExtraction() extracts ZIP uploads into
 * sys_get_temp_dir()/portfolio_zip_{uniqid} and cleans up in a finally block
 * — but a queue timeout kills the worker process with SIGKILL, which cannot
 * be caught and skips finally entirely, leaking the temp directory. This
 * command sweeps for and removes any such directory old enough that it
 * can't still belong to an in-progress job. AssembleBundleZip's temporary
 * {uuid}-bundle.zip leaks the same way and is swept by the same rule.
 */
class CleanupOrphanedZipTempDirs extends Command
{
    protected $signature = 'portfolio:cleanup-temp-dirs
                            {--dry-run : List what would be deleted, without deleting it}';

    protected $description = 'Delete orphaned portfolio_zip_* temp directories and temporary bundle ZIPs left behind by killed/timed-out jobs.';

    public function handle(PortfolioTempFiles $tempFiles): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $cutoff = time() - PortfolioTempFiles::MAX_AGE_SECONDS;

        $candidates = [...$tempFiles->extractionDirectories(), ...$tempFiles->bundleFiles()];
        $removed = 0;
        $skipped = 0;

        foreach ($candidates as $path) {
            $mtime = @filemtime($path);

            if ($mtime === false || $mtime >= $cutoff) {
                $skipped++;

                continue;
            }

            if ($dryRun) {
                $this->info("[DRY RUN] Would remove: {$path}");
                $removed++;

                continue;
            }

            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }

            $this->info("Removed: {$path}");
            $removed++;
        }

        Log::info('CleanupOrphanedZipTempDirs: completed', [
            'removed' => $removed,
            'skipped' => $skipped,
            'dry_run' => $dryRun,
        ]);

        $this->info("Done. Removed: {$removed}, skipped (too recent): {$skipped}.");

        return Command::SUCCESS;
    }

    private function removeDirectory(string $dir): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($files as $fileInfo) {
            if ($fileInfo->isDir()) {
                @rmdir($fileInfo->getRealPath());
            } else {
                @unlink($fileInfo->getRealPath());
            }
        }

        @rmdir($dir);
    }
}
