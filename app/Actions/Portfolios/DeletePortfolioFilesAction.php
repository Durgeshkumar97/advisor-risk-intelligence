<?php

declare(strict_types=1);

namespace App\Actions\Portfolios;

use App\Models\PortfolioFile;
use App\Support\StoredFile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Deletes clients' files: the uploads, their reports and, for a client that
 * came from a ZIP, the ZIP and the bundle made from it, then the rows.
 *
 * The ZIP and bundle go because they hold this client's file and report next to
 * the other clients'. The other clients lose nothing of their own: each has its
 * own copy of its file and its own report.
 *
 * Same rule as users:purge: the rows are the only record of where the files
 * are, so if one file cannot be deleted this throws with every row still in
 * place, and trying again finishes the job.
 */
class DeletePortfolioFilesAction
{
    /**
     * @param  Builder<PortfolioFile>  $query  the files to delete, all of one user
     * @return bool false, with nothing deleted, if one is still being processed
     */
    public function handle(Builder $query): bool
    {
        return DB::transaction(function () use ($query): bool {
            // Locked, so that a report finished a moment ago is in the list
            // and none can be added while the files are being deleted.
            $files = $query->lockForUpdate()->get();
            $zips = PortfolioFile::whereIn('id', $files->pluck('meta.extracted_from_zip_id')->filter()->unique())
                ->whereIn('user_id', $files->pluck('user_id')->unique())
                ->lockForUpdate()
                ->get();
            $rows = $files->concat($zips);

            // A job in progress would write a report or a bundle holding this
            // client after its row was gone, where nothing could find it.
            if ($rows->contains(fn (PortfolioFile $row) => $row->isBeingProcessed())) {
                return false;
            }

            $failures = StoredFile::deleteAll($rows->flatMap(fn (PortfolioFile $row) => StoredFile::fromPortfolioFile($row)));

            if ($failures !== []) {
                // Ids and counts only: this is logged and sent to Sentry.
                throw new RuntimeException('Portfolio files #'.$rows->modelKeys()[0].' and '.($rows->count() - 1).' related: could not delete from storage: '
                    .collect($failures)->map(fn (int $count, string $type) => "{$type}={$count}")->implode(', ').'. Rows kept.');
            }

            PortfolioFile::whereKey($rows->modelKeys())->delete();

            return true;
        });
    }
}
