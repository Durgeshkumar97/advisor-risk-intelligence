<?php

namespace App\Services;

use App\Services\RiskEngine\AssetRiskScorer;
use App\Services\RiskEngine\PortfolioRiskCalculator as Calculator;
use Illuminate\Support\Collection;

/**
 * ReportBreakdown
 *
 * What the report says about how its score was made, in RiskSignal's own
 * terms. Everything here is worked out for display from what is already
 * stored (the holdings and RiskScore meta). Nothing feeds the score.
 *
 * The report never labels a holding or the portfolio Low / Moderate /
 * Medium / High / Very High: those are the SEBI riskometer's words, and an
 * advisor reads them as a statement about the riskometer, which RiskSignal
 * does not compute. A holding's score is printed with where it came from; the
 * portfolio's with the facts it was built from.
 */
class ReportBreakdown
{
    /** Printed under page one's tiles, and in the report email. */
    public const RISKOMETER_NOTE = 'RiskSignal score (rules-based, 0–100). Not the SEBI riskometer.';

    public const ASSET_CLASSES = ['equity', 'debt', 'hybrid', 'commodity', 'other'];

    /**
     * A holding without a fund classification (stocks, bonds, cash, and funds
     * stored before classification existed) is placed by its asset type.
     */
    private const CLASS_BY_TYPE = [
        'stock' => 'equity',
        'foreign_stock' => 'equity',
        'bond' => 'debt',
        'cash' => 'debt',
        'commodity' => 'commodity',
    ];

    /**
     * The stock classifier's bands of annualised volatility, as risk_service
     * defines them (app/config.py: LOW_VOL_MAX = 25, HIGH_VOL_MIN = 45). The
     * keys are the service's own labels; the report prints only the range.
     */
    private const VOLATILITY_BANDS = [
        'Low' => 'under 25%',
        'Medium' => '25% to under 45%',
        'High' => '45% or more',
    ];

    /** Fund categories whose slug does not read well with underscores swapped for spaces. */
    private const CATEGORY_LABELS = [
        'large_mid' => 'Large & mid cap',
        'banking_psu' => 'Banking & PSU',
        'elss' => 'ELSS',
        'fmp' => 'Fixed maturity plan',
        'gilt_10y' => 'Gilt (10-year constant maturity)',
        'medium_long' => 'Medium to long duration',
        'equity_other' => 'Equity (other)',
        'debt_other' => 'Debt (other)',
        'hybrid_other' => 'Hybrid (other)',
        'equity_overseas' => 'Overseas equity',
        'sectoral_thematic' => 'Sectoral / thematic',
    ];

    /** The sentence buildNextAction() falls back to; the report states facts instead. */
    private const BAND_SENTENCE = '/^Overall risk score is in the (low|medium|high) band\b/i';

    /**
     * Where one holding's score came from, printed under the number.
     *
     *   fund, AMFI match      "AMFI: Small Cap Fund" (+ " (probable match)")
     *   fund, by name         "Flexi cap (classified by name)"
     *   stock, classified     "Volatility 18.4% a year (under 25%)"
     *   stock, not classified "Not individually scored (stock default 65)"
     *
     * An AMFI category is printed as AMFI names it, even when that name holds
     * a word like "Low" ("Low Duration Fund"): it is the category, not a level.
     */
    public static function holdingBasis($asset): string
    {
        $stock = $asset->meta['stock_risk'] ?? null;

        if ($asset->asset_type === 'stock' || $stock !== null) {
            $band = self::VOLATILITY_BANDS[$stock['risk_level'] ?? ''] ?? null;

            if (($stock['source'] ?? null) === AssetRiskScorer::SOURCE_LIVE) {
                $volatility = $stock['volatility'] ?? null;

                return match (true) {
                    // AssetRiskScorer only marks a stock live with a known band; a stored row without one still printed its number.
                    $band === null => 'Scored from market data',
                    $volatility === null => "Volatility {$band} a year",
                    default => sprintf('Volatility %s%% a year (%s)', self::trim((float) $volatility, 1), $band),
                };
            }

            if ($asset->asset_type === 'stock') {
                return sprintf('Not individually scored (stock default %d)', AssetRiskScorer::categoryDefault('stock'));
            }
        }

        $classification = $asset->meta['classification'] ?? null;
        $basis = $classification['basis'] ?? null;
        $amfi = $classification['amfi_category'] ?? null;

        if (in_array($basis, ['amfi', 'amfi_probable'], true) && $amfi) {
            $parts = explode(' - ', (string) $amfi, 2);

            return 'AMFI: '.trim(end($parts)).($basis === 'amfi_probable' ? ' (probable match)' : '');
        }

        if ($classification !== null && ! empty($classification['category'])) {
            $label = self::categoryLabel((string) $classification['category']);

            return $basis === 'name' ? $label.' (classified by name)' : $label;
        }

        return ReportProvenance::scoreBasisLabel($asset);
    }

    /**
     * Share of current value in each asset class, 0–100 to one decimal, in
     * ASSET_CLASSES order. Hybrids are their own class here; the equity
     * exposure the score uses counts part of them (see equityExposureLine).
     *
     * @return array<string, float>
     */
    public static function assetMix(Collection $assets): array
    {
        $mix = array_fill_keys(self::ASSET_CLASSES, 0.0);
        $total = (float) $assets->sum('current_value');

        if ($total <= 0) {
            return $mix;
        }

        foreach ($assets as $asset) {
            $class = $asset->meta['classification']['asset_class'] ?? null;
            $class = in_array($class, self::ASSET_CLASSES, true) ? $class : (self::CLASS_BY_TYPE[$asset->asset_type] ?? 'other');
            $mix[$class] += (float) $asset->current_value;
        }

        return array_map(fn (float $value) => round($value / $total * 100, 1), $mix);
    }

    public static function assetMixLine(array $mix): string
    {
        return 'Asset mix by current value: '.implode(' · ', array_map(
            fn (string $class) => ucfirst($class).' '.number_format($mix[$class] ?? 0, 1).'%',
            self::ASSET_CLASSES,
        ));
    }

    public static function equityExposureLine(array $meta): ?string
    {
        if (! isset($meta['equity_ratio_pct'])) {
            return null;
        }

        return sprintf(
            'Equity exposure used in the score: %s%% (hybrid funds counted at the midpoint of their SEBI equity range).',
            number_format((float) $meta['equity_ratio_pct'], 1),
        );
    }

    /**
     * The four factors, each with its sub-score, its weight and the points it
     * adds. Points use the stored (2-decimal) sub-scores, so their sum times
     * the multiplier matches the stored score to within rounding.
     *
     * @return array{rows: list<array{label: string, measures: string, score: float, weight: float, points: float}>, total: float, multiplier: float, multiplier_line: ?string}|null
     *                                                                                                                                                                               null for a score stored before the sub-scores were
     */
    public static function factors(array $meta): ?array
    {
        $factors = [
            ['Holding risk', "Average of the holdings' own scores, weighted by value", 'composition_score', Calculator::W_COMPOSITION],
            ['Concentration', "Half the concentration index (sum of squared value shares), half the largest holding's share", 'concentration_score', Calculator::W_CONCENTRATION],
            ['Equity exposure', 'Share of value counted as equity', 'equity_ratio_score', Calculator::W_EQUITY_RATIO],
            ['Loss against cost', 'Unrealised loss against cost: 0 with no loss, 100 at a 30% loss or more', 'drawdown_score', Calculator::W_DRAWDOWN],
        ];

        $rows = [];
        foreach ($factors as [$label, $measures, $key, $weight]) {
            if (! isset($meta[$key])) {
                return null;
            }

            $rows[] = [
                'label' => $label,
                'measures' => $measures,
                'score' => (float) $meta[$key],
                'weight' => $weight,
                'points' => (float) $meta[$key] * $weight,
            ];
        }

        $multiplier = (float) ($meta['market_multiplier'] ?? 1.0);

        return [
            'rows' => $rows,
            'total' => array_sum(array_column($rows, 'points')),
            'multiplier' => $multiplier,
            'multiplier_line' => abs($multiplier - 1.0) < 1e-9 ? null : 'Sum of points × market multiplier '.self::trim($multiplier, 2),
        ];
    }

    /**
     * The Market Risk Context box: which day's market data, its score, and the
     * multiplier it put on this portfolio's score. The snapshot also stores a
     * severity label, regime words and a warning text; none of them is printed
     * (the warning text is written as advice).
     */
    public static function marketContextLine(array $context): string
    {
        $line = sprintf('Market data as of %s. Market score: %s/100.', $context['date'], number_format((float) $context['score'], 0));

        return isset($context['multiplier_used'])
            ? $line.sprintf(' Market multiplier applied to the portfolio score: %s.', self::trim((float) $context['multiplier_used'], 2))
            : $line;
    }

    /**
     * The Observations lines: the calculator's flag-driven sentence, when it
     * has one, then the facts. The band-only fallback sentence is left out:
     * it names a band, and the facts say more.
     *
     * @param  array{name: string, share: float}|null  $largest  ReportHeadline::largestHolding()
     * @return list<string>
     */
    public static function observations(array $meta, ?array $largest, int $holdings): array
    {
        $lines = [];
        $sentence = trim((string) ($meta['next_action'] ?? ''));

        if ($sentence !== '' && ! preg_match(self::BAND_SENTENCE, $sentence)) {
            $lines[] = $sentence;
        }

        $facts = array_values(array_filter([
            isset($meta['equity_ratio_pct']) ? sprintf('equity exposure is %s%% of portfolio value', number_format((float) $meta['equity_ratio_pct'], 1)) : null,
            $largest ? sprintf('the largest holding is %s%% (%s)', number_format($largest['share'], 1), $largest['name']) : null,
            $holdings > 0 ? $holdings.' '.($holdings === 1 ? 'holding' : 'holdings') : null,
        ]));

        if ($facts) {
            $lines[] = ucfirst(implode('; ', $facts)).'.';
        }

        return $lines;
    }

    private static function categoryLabel(string $slug): string
    {
        return self::CATEGORY_LABELS[$slug] ?? ucfirst(str_replace('_', ' ', $slug));
    }

    /** 31.0 → "31", 18.4 → "18.4", 1.05 → "1.05". */
    private static function trim(float $value, int $decimals): string
    {
        return rtrim(rtrim(number_format($value, $decimals, '.', ''), '0'), '.');
    }
}
