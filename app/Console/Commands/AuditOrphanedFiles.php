<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\PortfolioTempFiles;
use App\Support\StoredFile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;
use Throwable;

/**
 * Counts stored files that no database row points to, and rows that point to a
 * file that is not there.
 *
 * Read-only: nothing in this class deletes, moves or writes, with or without
 * --dry-run. It prints counts and sizes, never a filename or a path: signup
 * documents from before 22 May 2026 kept the name they were uploaded with,
 * which can name a client.
 */
class AuditOrphanedFiles extends Command
{
    protected $signature = 'storage:orphans
                            {--dry-run : Accepted for clarity; this command never deletes anything}';

    protected $description = 'Count stored files no database row points to, and rows whose file is missing. Read-only.';

    /**
     * A file is written before its row is committed, so one this new may belong
     * to an upload or a job that has not finished.
     */
    private const RECENT_SECONDS = 3600;

    private const TYPE_UPLOADS = 'uploads (incl. ZIP-extracted)';

    private const TYPE_OTHER = 'other';

    /** @var array<string, array{files: int, bytes: int}> */
    private array $orphans = [];

    private int $recent = 0;

    private int $recentBytes = 0;

    public function handle(PortfolioTempFiles $tempFiles): int
    {
        $this->info('Read-only audit: nothing is deleted.');

        $types = [self::TYPE_UPLOADS, StoredFile::REPORT, StoredFile::BUNDLE, StoredFile::SIGNUP, self::TYPE_OTHER, 'temp extraction folders', 'temp bundle ZIPs'];
        $this->orphans = array_fill_keys($types, ['files' => 0, 'bytes' => 0]);

        // Everything is worked out before anything is printed. An exception from
        // the filesystem carries a path in its message, so it is never shown.
        try {
            // Files are listed BEFORE the rows are read: a file and row created
            // in between would otherwise be counted as an orphan.
            $onDisk = $this->filesOnDisk();
            $rowFiles = $this->filesRowsPointTo();

            $this->countOrphans($onDisk, $rowFiles);
            $this->countTempFiles($tempFiles);
            $missing = $this->missingFigures($rowFiles);
        } catch (Throwable $e) {
            $this->error('Could not read the stored files ('.class_basename($e).'). No figures are shown because they would be incomplete.');

            return Command::FAILURE;
        }

        $this->printOrphans(count($onDisk));
        $this->newLine();
        $this->line('ROWS WHOSE FILE IS MISSING (not at the path the row holds)');
        array_map($this->line(...), $missing);

        return Command::SUCCESS;
    }

    /**
     * Keyed by absolute path, because the default disk's root contains the
     * portfolios disk's and the same file must not be counted twice.
     *
     * @return array<string, array{disk: string, path: string}>
     */
    private function filesOnDisk(): array
    {
        $files = [];

        foreach (array_unique([StoredFile::PORTFOLIOS_DISK, config('filesystems.default'), 'local']) as $disk) {
            foreach (Storage::disk($disk)->allFiles() as $path) {
                if (basename($path) !== '.gitignore') {
                    $files[Storage::disk($disk)->path($path)] ??= ['disk' => $disk, 'path' => $path];
                }
            }
        }

        return $files;
    }

    /**
     * Includes soft-deleted users' rows: their files are still wanted until
     * users:purge runs.
     *
     * @return list<StoredFile>
     */
    private function filesRowsPointTo(): array
    {
        $files = [];

        foreach (DB::table('portfolio_files')->orderBy('id')->select(['id', 'path', 'report_path', 'bundle_report_path', 'meta'])->lazy() as $row) {
            array_push($files, ...StoredFile::fromPortfolioFile($row));
        }

        foreach (DB::table('client_intakes')->whereNotNull('document_path')->where('document_path', '!=', '')->pluck('document_path') as $path) {
            $files[] = StoredFile::fromSignupDocument($path);
        }

        return $files;
    }

    /**
     * @param  array<string, array{disk: string, path: string}>  $onDisk
     * @param  list<StoredFile>  $rowFiles
     */
    private function countOrphans(array $onDisk, array $rowFiles): void
    {
        $referenced = [];

        foreach ($rowFiles as $file) {
            foreach ($file->locations as ['disk' => $disk, 'path' => $path]) {
                $referenced[Storage::disk($disk)->path($path)] = true;
            }
        }

        foreach (array_diff_key($onDisk, $referenced) as ['disk' => $disk, 'path' => $path]) {
            $this->count(
                $this->typeOf($path),
                Storage::disk($disk)->size($path),
                Storage::disk($disk)->lastModified($path),
            );
        }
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
        if ($modifiedAt > time() - self::RECENT_SECONDS) {
            $this->recent++;
            $this->recentBytes += $bytes;

            return;
        }

        $this->orphans[$type]['files']++;
        $this->orphans[$type]['bytes'] += $bytes;
    }

    private function typeOf(string $path): string
    {
        return match (true) {
            str_starts_with($path, 'private_uploads/') => StoredFile::SIGNUP,
            str_starts_with($path, 'reports/') && str_ends_with($path, '-bundle.zip') => StoredFile::BUNDLE,
            str_starts_with($path, 'reports/') && str_ends_with($path, '.pdf') => StoredFile::REPORT,
            preg_match('#^\d{4}/\d{2}/[^/]+$#', $path) === 1 => self::TYPE_UPLOADS,
            default => self::TYPE_OTHER,
        };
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

            if ($file->type !== StoredFile::SIGNUP && str_starts_with($file->path, StoredFile::MIGRATION_PREFIX)) {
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
