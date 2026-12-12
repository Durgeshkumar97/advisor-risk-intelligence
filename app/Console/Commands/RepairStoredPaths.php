<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\StoredFile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One-time repair of the paths the 2026_06_26 migration changed.
 *
 * It put "portfolios/" in front of every path in portfolio_files, for a change
 * to the disk root that never shipped. Those rows point one folder too deep,
 * so downloads of their files answer 404 although the files are there.
 *
 * Only rows are written, never files. A dry run unless --apply is given;
 * prints counts, never a filename or a path.
 */
class RepairStoredPaths extends Command
{
    protected $signature = 'storage:repair-paths
                            {--apply : Write the changes; without it nothing is changed}';

    protected $description = 'Point portfolio_files rows changed by the June path migration back at their files. Dry run unless --apply.';

    /** Which column holds each type's path. */
    private const COLUMNS = [
        StoredFile::UPLOAD => 'path',
        StoredFile::EXTRACTED => 'path',
        StoredFile::REPORT => 'report_path',
        StoredFile::BUNDLE => 'bundle_report_path',
    ];

    /** Row ids and column names of every change, never a path. */
    private const RECORD = 'logs/path-repair.log';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');

        try {
            [$repairs, $occupied, $notFound] = $this->plan();
            $changed = $apply ? $this->apply($repairs) : 0;
        } catch (Throwable $e) {
            // The message can contain a path or a query.
            $this->error('Stopped ('.class_basename($e).'). No row was changed.');

            return Command::FAILURE;
        }

        $this->info($apply ? 'Paths repaired. No file was touched.' : '[DRY RUN] Nothing is changed. Add --apply to write.');
        $this->newLine();
        $this->line('PATHS CARRYING THE JUNE MIGRATION\'S "portfolios/" PREFIX');

        foreach (array_keys(self::COLUMNS) as $type) {
            $this->line("  {$type}: ".count(array_filter($repairs, fn (array $repair) => $repair['type'] === $type)).' to repair');
        }

        $this->line('  TOTAL: '.count($repairs).' to repair');
        $this->line("  Left alone: {$occupied} with a file at the stored path, {$notFound} whose file was not found");

        if ($apply) {
            $this->line("  Rows' paths changed: {$changed} (row ids recorded in storage/".self::RECORD.')');
        }

        return Command::SUCCESS;
    }

    /**
     * @return array{0: list<array{id: int, type: string, column: string, from: string, to: string}>, 1: int, 2: int}
     */
    private function plan(): array
    {
        $repairs = [];
        $occupied = 0;
        $notFound = 0;

        $rows = DB::table('portfolio_files')->select(['id', 'path', 'report_path', 'bundle_report_path', 'meta'])->lazyById();

        foreach ($rows as $row) {
            foreach (StoredFile::fromPortfolioFile($row) as $file) {
                if (! $file->hasMigrationPrefix()) {
                    continue;
                }

                if ($file->existsWhereStored()) {
                    $occupied++;
                } elseif (! $file->existsInOlderPlace()) {
                    $notFound++;
                } else {
                    $repairs[] = [
                        'id' => $row->id,
                        'type' => $file->type,
                        'column' => self::COLUMNS[$file->type],
                        'from' => $file->path,
                        'to' => $file->locations[1]['path'],
                    ];
                }
            }
        }

        return [$repairs, $occupied, $notFound];
    }

    /**
     * All or nothing, and only where the row still holds the path it had when
     * the plan was made.
     *
     * @param  list<array{id: int, type: string, column: string, from: string, to: string}>  $repairs
     */
    private function apply(array $repairs): int
    {
        return DB::transaction(function () use ($repairs): int {
            $changed = [];

            foreach ($repairs as ['id' => $id, 'column' => $column, 'from' => $from, 'to' => $to]) {
                if (DB::table('portfolio_files')->where('id', $id)->where($column, $from)->update([$column => $to]) === 1) {
                    $changed[$column][] = $id;
                }
            }

            // Enough to undo it: put the prefix back on these rows' columns.
            // In a file of its own, because LOG_LEVEL can be set to drop an
            // info line; inside the transaction, so that no change is kept
            // without its record.
            if ($changed !== []) {
                Log::build(['driver' => 'single', 'path' => storage_path(self::RECORD), 'level' => 'info'])
                    ->info('Removed the "portfolios/" prefix', ['row_ids_by_column' => $changed]);
            }

            return array_sum(array_map('count', $changed));
        });
    }
}
