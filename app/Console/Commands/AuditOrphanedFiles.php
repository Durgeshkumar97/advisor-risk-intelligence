<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\OrphanedFile;
use App\Support\PortfolioTempFiles;
use App\Support\Quarantine;
use App\Support\StoredFile;
use App\Support\StoredFileIndex;
use Illuminate\Console\Command;
use Illuminate\Support\Number;
use Throwable;

/**
 * Counts stored files that no database row points to, and rows that point to a
 * file that is not there.
 *
 * Read-only: nothing in this class deletes, moves or changes a file, with or
 * without --dry-run. (Opening the quarantine disk creates its empty folder the
 * first time.) It prints counts and sizes, never a filename or a path: signup
 * documents from before 22 May 2026 kept the name they were uploaded with,
 * which can name a client.
 */
class AuditOrphanedFiles extends Command
{
    protected $signature = 'storage:orphans
                            {--dry-run : Accepted for clarity; this command never deletes anything}';

    protected $description = 'Count stored files no database row points to, and rows whose file is missing. Read-only.';

    /** @var array<string, array{files: int, bytes: int}> */
    private array $orphans = [];

    private int $recent = 0;

    private int $recentBytes = 0;

    public function handle(StoredFileIndex $index, PortfolioTempFiles $tempFiles, Quarantine $quarantine): int
    {
        $this->info('Read-only audit: nothing is deleted.');

        $types = [OrphanedFile::UPLOADS, StoredFile::REPORT, StoredFile::BUNDLE, StoredFile::SIGNUP, OrphanedFile::OTHER, 'temp extraction folders', 'temp bundle ZIPs'];
        $this->orphans = array_fill_keys($types, ['files' => 0, 'bytes' => 0]);

        // Everything is worked out before anything is printed. An exception from
        // the filesystem carries a path in its message, so it is never shown.
        try {
            // Files are listed BEFORE the rows are read: a file and row created
            // in between would otherwise be counted as an orphan.
            $onDisk = $index->filesOnDisk();
            $rowFiles = $index->filesRowsPointTo();

            foreach ($index->orphans($onDisk, $rowFiles) as $file) {
                $this->count($file->type, $file->bytes, $file->modifiedAt);
            }

            $this->countTempFiles($tempFiles);
            $missing = $this->missingFigures($rowFiles);
            $batches = $quarantine->batches();
        } catch (Throwable $e) {
            $this->error('Could not read the stored files ('.class_basename($e).'). No figures are shown because they would be incomplete.');

            return Command::FAILURE;
        }

        $this->printOrphans(count($onDisk));
        $this->newLine();
        $this->line('ROWS WHOSE FILE IS MISSING (not at the path the row holds)');
        array_map($this->line(...), $missing);

        $this->newLine();
        $this->line('IN QUARANTINE (moved by storage:quarantine-orphans)');
        $this->line($this->figures(count($batches).' batch(es), files', array_sum(array_column($batches, 'files')), array_sum(array_column($batches, 'bytes'))));

        return Command::SUCCESS;
    }

    private function countTempFiles(PortfolioTempFiles $tempFiles): void
    {
        foreach ($tempFiles->extractionDirectories() as $directory) {
            $bytes = 0;

            foreach (glob($directory.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
                $bytes += (int) @filesize($file);
            }

            $this->count('temp extraction folders', $bytes, (int) @filemtime($directory));
        }

        foreach ($tempFiles->bundleFiles() as $file) {
            $this->count('temp bundle ZIPs', (int) @filesize($file), (int) @filemtime($file));
        }
    }

    private function count(string $type, int $bytes, int $modifiedAt): void
    {
        if ($modifiedAt > time() - OrphanedFile::RECENT_SECONDS) {
            $this->recent++;
            $this->recentBytes += $bytes;

            return;
        }

        $this->orphans[$type]['files']++;
        $this->orphans[$type]['bytes'] += $bytes;
    }

    private function printOrphans(int $scanned): void
    {
        $this->newLine();
        $this->line('FILES NO DATABASE ROW POINTS TO');

        foreach ($this->orphans as $type => ['files' => $files, 'bytes' => $bytes]) {
            $this->line($this->figures($type, $files, $bytes));
        }

        $this->line($this->figures('TOTAL', array_sum(array_column($this->orphans, 'files')), array_sum(array_column($this->orphans, 'bytes'))));
        $this->line("  Not counted above: {$this->recent} unreferenced file(s) under 1 hour old ({$this->size($this->recentBytes)}), which may be in use.");
        $this->line("  Stored files checked: {$scanned}");
    }

    /**
     * The check for the 2026_06_26 migration: rows it changed point one folder
     * too deep, so the app cannot find their files although they are on disk.
     *
     * @param  list<StoredFile>  $rowFiles
     * @return list<string>
     */
    private function missingFigures(array $rowFiles): array
    {
        $counts = array_fill_keys(StoredFile::TYPES, ['paths' => 0, 'missing' => 0, 'elsewhere' => 0]);
        $prefixed = 0;

        foreach ($rowFiles as $file) {
            $counts[$file->type]['paths']++;

            if ($file->hasMigrationPrefix()) {
                $prefixed++;
            }

            if (! $file->existsWhereStored()) {
                $counts[$file->type]['missing']++;
                $counts[$file->type]['elsewhere'] += (int) $file->existsInOlderPlace();
            }
        }

        $lines = [];

        foreach ($counts as $type => ['paths' => $paths, 'missing' => $missing, 'elsewhere' => $elsewhere]) {
            $gone = $missing - $elsewhere;
            $lines[] = "  {$type}: {$missing} missing of {$paths} ({$elsewhere} found in an older place, {$gone} not found at all)";
        }

        $lines[] = "  Paths carrying the June migration's \"portfolios/\" prefix: {$prefixed}";

        return $lines;
    }

    private function figures(string $label, int $files, int $bytes): string
    {
        return "  {$label}: {$files} ({$this->size($bytes)})";
    }

    private function size(int $bytes): string
    {
        return Number::fileSize($bytes, precision: 1);
    }
}
