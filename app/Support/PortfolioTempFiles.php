<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Str;

/**
 * What ZIP processing can leave in the system temp directory.
 *
 * Both jobs clean up in a finally block, but a worker killed with SIGKILL (a
 * queue timeout, or the host running out of memory) never reaches it. No
 * database row points to either kind.
 */
final class PortfolioTempFiles
{
    /**
     * Older than this, no job can still be using it: the longest job timeout is
     * 300s, and 1 hour is comfortably longer than timeout + retry/backoff.
     */
    public const MAX_AGE_SECONDS = 3600;

    private readonly string $directory;

    public function __construct(?string $directory = null)
    {
        $this->directory = $directory ?? sys_get_temp_dir();
    }

    /**
     * portfolio_zip_{uniqid}/ from ProcessPortfolioFile: extracted client files.
     *
     * @return list<string>
     */
    public function extractionDirectories(): array
    {
        return glob($this->directory.DIRECTORY_SEPARATOR.'portfolio_zip_*', GLOB_ONLYDIR) ?: [];
    }

    /**
     * {uuid}-bundle.zip from AssembleBundleZip: every client's PDF report. The
     * directory is shared with other programs, so only names that are exactly
     * a UUID plus the suffix count.
     *
     * @return list<string>
     */
    public function bundleFiles(): array
    {
        $files = glob($this->directory.DIRECTORY_SEPARATOR.'*-bundle.zip') ?: [];

        return array_values(array_filter(
            $files,
            fn (string $file) => is_file($file) && Str::isUuid(basename($file, '-bundle.zip')),
        ));
    }
}
