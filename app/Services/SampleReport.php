<?php

namespace App\Services;

use App\Models\PortfolioAsset;
use App\Services\RiskEngine\PortfolioRiskCalculator;
use Illuminate\Support\Collection;

/**
 * SampleReport
 *
 * The landing page's illustrative report, produced by the real engine from
 * an invented portfolio, so the page can never claim something a real report
 * would not print. The holdings are unsaved models held in memory and the
 * calculator is given its multiplier (1.0, neutral), so building the sample
 * reads no database table and makes no HTTP call.
 *
 * Every name and amount is invented. The holdings are chosen so the three
 * flags the page has always shown fire: equity above 90%, a largest holding
 * of 42%, and holdings more than 7% below cost.
 */
class SampleReport
{
    /**
     * Seven invented holdings: 1,00,000 now against 1,11,900 paid.
     * [name, type, current value, cost, holding score, asset class, equity share]
     */
    private const HOLDINGS = [
        ['Example Flexi Cap Fund', 'mutual_fund', 42000, 46000, 55, 'equity', 1.0],
        ['Example Mid Cap Fund', 'mutual_fund', 16000, 18500, 60, 'equity', 1.0],
        ['Example Small Cap Fund', 'mutual_fund', 13000, 16000, 63, 'equity', 1.0],
        ['Example Large Cap Fund', 'mutual_fund', 12000, 12500, 50, 'equity', 1.0],
        ['Example Industries Ltd', 'stock', 7000, 8000, 65, null, null],
        ['Example Bank Ltd', 'stock', 5000, 6000, 65, null, null],
        ['Example Liquid Fund', 'mutual_fund', 5000, 4900, 8, 'debt', 0.0],
    ];

    /** @return Collection<int, PortfolioAsset> unsaved */
    public static function holdings(): Collection
    {
        return collect(self::HOLDINGS)->map(fn (array $h) => new PortfolioAsset([
            'name' => $h[0],
            'asset_type' => $h[1],
            'quantity' => 1,
            'current_value' => $h[2],
            'invested_value' => $h[3],
            'profit_loss' => $h[2] - $h[3],
            'risk_score' => $h[4],
            'meta' => $h[5] === null ? [] : ['classification' => [
                'basis' => 'amfi', 'category' => 'sample', 'asset_class' => $h[5],
                'equity_share' => $h[6], 'amfi_category' => null,
            ]],
        ]));
    }

    /**
     * @return array{score: float, equity_pct: float, largest: ?array{name: string, share: float}, holdings: int, flags: list<string>, flag_lines: list<string>, observations: list<string>}
     */
    public static function build(): array
    {
        $assets = self::holdings();
        $result = (new PortfolioRiskCalculator)->calculate($assets, 1.0);
        $largest = ReportHeadline::largestHolding($assets);
        $meta = array_merge($result['meta'], ['next_action' => $result['next_action']]);

        return [
            'score' => (float) $result['score'],
            'equity_pct' => (float) $result['meta']['equity_ratio_pct'],
            'largest' => $largest,
            'holdings' => $assets->count(),
            'flags' => $result['risk_flags'],
            'flag_lines' => array_map(
                fn (string $flag) => ReportHeadline::flagLine($flag, $largest['share'] ?? null, $assets->count()),
                $result['risk_flags'],
            ),
            'observations' => ReportBreakdown::observations($meta, $largest, $assets->count()),
        ];
    }
}
