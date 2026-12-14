<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\PortfolioFile;
use App\Models\RiskScore;
use App\Support\OrphanedFile;
use App\Support\Quarantine;
use App\Support\StoredFile;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;
use Throwable;

/**
 * One-time clean-up of what deleting a portfolio left behind until December
 * 2026: the reports, the ZIP and bundle the client was in, their rows, and the
 * scores. Deleting a portfolio now does all of this itself.
 *
 * Moves the files to quarantine (deleted after 7 days), then removes the rows.
 * A row whose file cannot be moved stays, and the next run tries again. Rows
 * come back only from a database backup.
 *
 * A dry run unless --apply is given with --expect and the exact number of rows.
 * Prints counts and sizes, never a filename or a path.
 */
class QuarantineDeletedPortfolios extends Command
{
    protected $signature = 'storage:quarantine-deleted-portfolios
                            {--apply : Move the files and remove the rows; without it nothing is changed}
                            {--expect= : With --apply: how many rows should be removed; any other number stops the command}';

    protected $description = 'One-time: quarantine the files of portfolios deleted before December 2026 and remove their rows. Dry run unless --apply.';

    public function handle(Quarantine $quarantine): int
    {
        try {
            return $this->cleanUp($quarantine);
        } catch (Throwable $e) {
            // The message can contain a path.
            return $this->refuse('Stopped early ('.class_basename($e).'). Run it again without --apply to see where things stand.');
        }
    }

    private function cleanUp(Quarantine $quarantine): int
    {
        $apply = (bool) $this->option('apply');
        $rows = $this->rowsOfDeletedPortfolios();
        $scores = RiskScore::whereNull('portfolio_id')->withHoldings();

        $this->info($apply ? 'Cleaning up after deleted portfolios.' : '[DRY RUN] Nothing is changed. Add --apply --expect=N to clean up.');
        $this->newLine();
        $this->line('ROWS OF DELETED PORTFOLIOS, TO BE REMOVED');
        $this->line('  clients\' files: '.$rows->reject->isZip()->count());
        $this->line('  ZIPs that hold a deleted client: '.$rows->filter->isZip()->count());
        $this->line("  TOTAL rows: {$rows->count()}");
        $this->newLine();
        $this->line('THEIR FILES, TO BE MOVED TO QUARANTINE');
        $this->listFiles($rows);
        $this->newLine();
        $this->line("Risk scores to remove: {$scores->count()}");
        $this->newLine();
        $this->listUploadsWithoutPortfolio();

        if (! $apply) {
            return Command::SUCCESS;
        }

        if ($this->option('expect') !== (string) $rows->count()) {
            return $this->refuse('Nothing was changed: --expect must be given and match TOTAL rows above.');
        }

        $batch = $quarantine->newBatch();
        $counts = ['rows_removed' => 0, 'rows_kept' => 0, 'files_moved' => 0];

        foreach ($rows as $row) {
            $moved = $this->quarantineRow($row, $quarantine, $batch);
            $counts[$moved === null ? 'rows_kept' : 'rows_removed']++;
            $counts['files_moved'] += (int) $moved;
        }

        $counts['scores_removed'] = $scores->delete();

        Log::info('QuarantineDeletedPortfolios: cleaned up', ['batch' => $batch] + $counts);

        $this->newLine();
        $this->line("  Removed: {$counts['rows_removed']} row(s) and {$counts['scores_removed']} score(s). Moved: {$counts['files_moved']} file(s) to batch {$batch}, deleted after ".Quarantine::KEEP_DAYS.' days.');

        return $counts['rows_kept'] === 0
            ? Command::SUCCESS
            : $this->refuse("{$counts['rows_kept']} row(s) kept because a file could not be moved. Run the command again.");
    }

    /**
     * ZIPs first: a ZIP is recognised by the clients missing from it.
     *
     * @return Collection<int, PortfolioFile>
     */
    private function rowsOfDeletedPortfolios(): Collection
    {
        return PortfolioFile::query()
            ->where(fn ($query) => $query->whereNull('portfolio_id')->orWhere('path', 'like', '%.zip'))
            ->orderBy('id')
            ->get()
            ->filter(fn (PortfolioFile $row) => ! $row->isBeingProcessed() && $row->belongsToDeletedPortfolio())
            ->sortByDesc(fn (PortfolioFile $row) => $row->isZip())
            ->values();
    }

    /** @return ?int files moved, or null if one could not be and the row was kept */
    private function quarantineRow(PortfolioFile $row, Quarantine $quarantine, string $batch): ?int
    {
        return DB::transaction(function () use ($row, $quarantine, $batch): ?int {
            $files = $this->storedFiles($row);
            $moved = count(array_filter($files, fn (OrphanedFile $file) => $quarantine->take($file, $batch)));

            if ($moved < count($files)) {
                return null;
            }

            $row->delete();

            return $moved;
        });
    }

    /**
     * The row's files that are on disk, wherever an older version put them.
     *
     * @return list<OrphanedFile>
     */
    private function storedFiles(PortfolioFile $row): array
    {
        $files = [];

        foreach (StoredFile::fromPortfolioFile($row) as $stored) {
            foreach ($stored->locations as ['disk' => $disk, 'path' => $path]) {
                if (Storage::disk($disk)->exists($path)) {
                    $files[] = new OrphanedFile($disk, $path, Storage::disk($disk)->size($path), Storage::disk($disk)->lastModified($path));
                }
            }
        }

        return $files;
    }

    /** @param  Collection<int, PortfolioFile>  $rows */
    private function listFiles(Collection $rows): void
    {
        $files = $rows->flatMap(fn (PortfolioFile $row) => $this->storedFiles($row));

        foreach ([OrphanedFile::UPLOADS, StoredFile::REPORT, StoredFile::BUNDLE, OrphanedFile::OTHER] as $type) {
            $this->line("  {$type}: ".$this->figures($files->where('type', $type)));
        }

        $this->line('  TOTAL files: '.$this->figures($files));
    }

    /**
     * Until 6 October 2026 a single file could be uploaded without choosing a
     * portfolio, and then failed. Nobody deleted those, so they are only counted.
     */
    private function listUploadsWithoutPortfolio(): void
    {
        $uploads = PortfolioFile::whereNull('portfolio_id')->get()
            ->reject(fn (PortfolioFile $row) => $row->isZip() || $row->belongsToDeletedPortfolio())
            ->map(fn (PortfolioFile $row) => $this->storedFiles($row));

        $this->line('LEFT ALONE: UPLOADS THAT NEVER HAD A PORTFOLIO');
        $this->line('  still stored: '.$uploads->filter()->count().' ('.Number::fileSize($uploads->flatten()->sum('bytes'), precision: 1).')');
        // Never stored, or the failed upload of a portfolio deleted since: nothing records which.
        $this->line('  file already gone: '.$uploads->reject(fn (array $files) => $files !== [])->count());
    }

    /** @param  \Illuminate\Support\Collection<int, OrphanedFile>  $files */
    private function figures(\Illuminate\Support\Collection $files): string
    {
        return $files->count().' ('.Number::fileSize($files->sum('bytes'), precision: 1).')';
    }

    private function refuse(string $message): int
    {
        $this->error($message);

        return Command::FAILURE;
    }
}
