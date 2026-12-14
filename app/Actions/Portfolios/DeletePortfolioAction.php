<?php

declare(strict_types=1);

namespace App\Actions\Portfolios;

use App\Models\Portfolio;
use App\Models\PortfolioFile;
use App\Models\RiskScore;
use Illuminate\Support\Facades\DB;

/**
 * Deletes a portfolio and everything held about that client: its files (see
 * DeletePortfolioFilesAction), its scores, then the portfolio. If a file cannot
 * be deleted this throws with every row still in place.
 */
class DeletePortfolioAction
{
    public function __construct(private readonly DeletePortfolioFilesAction $deleteFiles) {}

    /**
     * @return bool false, with nothing deleted, if a file is still being processed
     */
    public function handle(Portfolio $portfolio): bool
    {
        return DB::transaction(function () use ($portfolio): bool {
            if (! $this->deleteFiles->handle(PortfolioFile::where('portfolio_id', $portfolio->id))) {
                return false;
            }

            // Neither the files' rows nor the scores go with the portfolio:
            // both foreign keys are nullOnDelete. Its holdings and risk profile
            // do cascade.
            RiskScore::where('portfolio_id', $portfolio->id)->delete();
            $portfolio->delete();

            return true;
        });
    }
}
