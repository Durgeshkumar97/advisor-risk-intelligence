<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\OrphanedFile;
use App\Support\Quarantine;
use App\Support\StoredFile;
use App\Support\StoredFileIndex;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Number;
use Throwable;

/**
 * Moves stored files no database row points to into a private quarantine
 * folder, and deletes batches that have been there for more than 7 days.
 *
 * A dry run unless --apply is given. Moving also needs --expect with the exact
 * number of files: against a wrong or empty database every file looks like an
 * orphan. Prints counts and sizes, never a filename or a path.
 */
class QuarantineOrphanedFiles extends Command
{
    protected $signature = 'storage:quarantine-orphans
                            {--apply : Move (or delete) the files; without it nothing is changed}
                            {--expect= : With --apply: how many files should be moved; any other number stops the command}
                            {--delete-expired : Instead of moving, delete batches quarantined more than 7 days ago}';

    protected $description = 'Move files no database row points to into quarantine, or delete expired quarantine batches. Dry run unless --apply.';

    /** "Other" files are only counted: nothing here knows what they are. */
    private const MOVABLE = [OrphanedFile::UPLOADS, StoredFile::REPORT, StoredFile::BUNDLE, StoredFile::SIGNUP];

    public function handle(StoredFileIndex $index, Quarantine $quarantine): int
    {
        try {
            return $this->option('delete-expired') ? $this->deleteExpired($quarantine) : $this->moveOrphans($index, $quarantine);
        } catch (Throwable $e) {
            // The message can contain a path.
            return $this->refuse('Stopped early ('.class_basename($e).'). Run storage:orphans to see where things stand.');
        }
    }

    private function moveOrphans(StoredFileIndex $index, Quarantine $quarantine): int
    {
        $apply = (bool) $this->option('apply');

        $onDisk = $index->filesOnDisk();
        $rowFiles = $index->filesRowsPointTo();
        $orphans = $index->orphans($onDisk, $rowFiles);

        $movable = array_values(array_filter($orphans, fn (OrphanedFile $file) => ! $file->isRecent() && in_array($file->type, self::MOVABLE, true)));
        $recent = count(array_filter($orphans, fn (OrphanedFile $file) => $file->isRecent()));
        $other = count($orphans) - count($movable) - $recent;
        $prefixed = count(array_filter($rowFiles, fn (StoredFile $file) => $file->hasMigrationPrefix()));

        $this->info($apply ? 'Moving orphaned files to quarantine.' : '[DRY RUN] Nothing is moved. Add --apply --expect=N to move.');
        $this->newLine();
        $this->line('FILES NO DATABASE ROW POINTS TO, TO BE MOVED');

        foreach (self::MOVABLE as $type) {
            $this->line($this->figures($type, array_filter($movable, fn (OrphanedFile $file) => $file->type === $type)));
        }

        $this->line($this->figures('TOTAL', $movable));
        $this->line("  Left where they are: {$recent} under 1 hour old, {$other} of type \"other\"");

        if ($prefixed > 0) {
            $problem = "{$prefixed} path(s) still carry the June \"portfolios/\" prefix. Run storage:repair-paths first.";

            if ($apply) {
                return $this->refuse("Nothing was moved: {$problem}");
            }

            $this->warn("  --apply will refuse: {$problem}");
        }

        if (! $apply) {
            return Command::SUCCESS;
        }

        if ($this->option('expect') !== (string) count($movable)) {
            return $this->refuse('Nothing was moved: --expect must be given and match the TOTAL above.');
        }

        return $movable === [] ? Command::SUCCESS : $this->move($movable, $index, $quarantine);
    }

    /** @param  list<OrphanedFile>  $files */
    private function move(array $files, StoredFileIndex $index, Quarantine $quarantine): int
    {
        $batch = $quarantine->newBatch();
        $counts = ['moved' => 0, 'now_has_a_row' => 0, 'failed' => 0];

        foreach ($files as $file) {
            if ($index->hasRow($file)) {
                $counts['now_has_a_row']++;
            } else {
                $counts[$quarantine->take($file, $batch) ? 'moved' : 'failed']++;
            }
        }

        Log::info('QuarantineOrphanedFiles: moved orphaned files', ['batch' => $batch] + $counts);

        $this->newLine();
        $this->line("  Moved: {$counts['moved']}. Left because a row now points to them: {$counts['now_has_a_row']}. Could not be moved: {$counts['failed']}.");
        $this->line("  Batch {$batch}; it can be deleted after ".Quarantine::KEEP_DAYS.' days.');

        return $counts['failed'] === 0 ? Command::SUCCESS : Command::FAILURE;
    }

    private function deleteExpired(Quarantine $quarantine): int
    {
        if ($this->option('expect') !== null) {
            return $this->refuse('Nothing was deleted: --expect is for moving files, not for --delete-expired.');
        }

        $apply = (bool) $this->option('apply');
        $batches = $quarantine->batches();
        $expired = array_filter($batches, fn (array $batch) => $batch['expired']);
        $kept = count($batches) - count($expired);
        $files = array_sum(array_column($expired, 'files'));
        $size = Number::fileSize(array_sum(array_column($expired, 'bytes')), precision: 1);

        $this->info($apply ? 'Deleting expired quarantine batches.' : '[DRY RUN] Nothing is deleted. Add --apply to delete.');
        $this->line('  Quarantined more than '.Quarantine::KEEP_DAYS.' days ago: '.count($expired)." batch(es), {$files} file(s) ({$size})");
        $this->line("  Kept: {$kept} newer batch(es)");

        if (! $apply || $expired === []) {
            return Command::SUCCESS;
        }

        $failed = 0;

        foreach (array_keys($expired) as $batch) {
            $failed += (int) ! $quarantine->delete($batch);
        }

        Log::info('QuarantineOrphanedFiles: deleted expired batches', ['batches' => count($expired), 'files' => $files, 'failed_batches' => $failed]);

        if ($failed > 0) {
            return $this->refuse("{$failed} batch(es) could not be deleted completely. The next run tries again.");
        }

        $this->line('  Deleted.');

        return Command::SUCCESS;
    }

    private function refuse(string $message): int
    {
        $this->error($message);

        return Command::FAILURE;
    }

    /** @param  array<OrphanedFile>  $files */
    private function figures(string $label, array $files): string
    {
        $bytes = array_sum(array_map(fn (OrphanedFile $file) => $file->bytes, $files));

        return "  {$label}: ".count($files).' ('.Number::fileSize($bytes, precision: 1).')';
    }
}
