<?php

declare(strict_types=1);

namespace App\Actions\Portfolios;

use App\Models\Portfolio;
use App\Models\PortfolioFile;
use App\Models\RiskScore;
use App\Support\StoredFile;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Deletes a portfolio and everything held about that client.
 *
 * Same rule as users:purge: collect the paths, delete the files, then the rows.
 * The rows are the only record of where the files are, so if one file cannot be
 * deleted this throws with every row still in place, and trying again finishes
 * the job.
 *
 * If the client came from a ZIP, the ZIP and the bundle made from it hold this
 * client's file and report next to the other clients'. Both are deleted, with
 * the ZIP's row. The other clients lose nothing of their own: each has its own
 * copy of its file and its own report.
 */
class DeletePortfolioAction
{
    /** A file still "processing" after this long was abandoned by a killed worker. */
    private const ABANDONED_AFTER_MINUTES = 60;

    /**
     * @return bool false, with nothing deleted, if a file is still being processed
     */
    public function handle(Portfolio $portfolio): bool
    {
        return DB::transaction(function () use ($portfolio): bool {
            // Locked, so that a report finished a moment ago is in the list
            // and none can be added while the files are being deleted.
            $files = PortfolioFile::where('portfolio_id', $portfolio->id)->lockForUpdate()->get();
            $zips = PortfolioFile::whereIn('id', $files->pluck('meta.extracted_from_zip_id')->filter()->unique())
                ->where('user_id', $portfolio->user_id)
                ->lockForUpdate()
                ->get();
            $rows = $files->concat($zips);

            // A job in progress would write a report or a bundle holding this
            // client after its row was gone, where nothing could find it.
            if ($this->inProgress($rows)) {
                return false;
            }

            $failures = StoredFile::deleteAll($rows->flatMap(fn (PortfolioFile $row) => StoredFile::fromPortfolioFile($row)));

            if ($failures !== []) {
                // Counts only: this is logged and sent to Sentry.
                throw new RuntimeException("Portfolio #{$portfolio->id}: could not delete from storage: "
                    .collect($failures)->map(fn (int $count, string $type) => "{$type}={$count}")->implode(', ').'. Rows kept.');
            }

            // Neither table's rows go with the portfolio: both foreign keys are
            // nullOnDelete. Its holdings and risk profile do cascade.
            PortfolioFile::whereKey($rows->modelKeys())->delete();
            RiskScore::where('portfolio_id', $portfolio->id)->delete();
            $portfolio->delete();

            return true;
        });
    }

    /** @param  Collection<int, PortfolioFile>  $rows */
    private function inProgress(Collection $rows): bool
    {
        return $rows->contains(fn (PortfolioFile $row) => $row->isProcessing()
            && $row->updated_at > now()->subMinutes(self::ABANDONED_AFTER_MINUTES));
    }
}
