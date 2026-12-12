<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mail\RiskReportMail;
use App\Models\Portfolio;
use App\Models\PortfolioAsset;
use App\Models\PortfolioFile;
use App\Models\RiskScore;
use App\Models\User;
use App\Services\ReportBreakdown;
use App\Services\RiskEngine\AssetRiskScorer;
use App\Services\RiskEngine\PortfolioRiskCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Tests\Support\RiskometerWords;
use Tests\TestCase;

/**
 * The report states what RiskSignal's own score is made of, in its own
 * terms, and never in the words of the SEBI riskometer.
 *
 * A holding's score is printed with where it came from (its AMFI category,
 * the name it was classified by, a stock's measured volatility, or the stock
 * default) and never with a Low / Moderate / Medium / High / Very High label:
 * those are the riskometer's words, and an advisor reads them as a claim
 * about the riskometer. Page one shows the number and the equity exposure,
 * not a band word. The sub-scores the calculator already stores are printed
 * as facts, with their weights.
 *
 * All names and amounts are invented.
 */
class ReportTrustTest extends TestCase
{
    use RefreshDatabase;

    /** The riskometer's level words, matched as whole words. */
    private const RISKOMETER_WORDS = RiskometerWords::PATTERN;

    /** Prescriptive words, as in ReportFlagWordingTest and ScoreProvenanceTest. */
    private const PRESCRIPTIVE = ['should', 'consider', 'recommend', 'reduce', 'increase', 'rebalance', 'action', 'suitable', 'appropriate'];

    private function fund(string $name, float $current, float $invested, float $score, string $class, float $equityShare, ?string $amfi, string $basis = 'amfi', string $category = 'x', string $type = 'mutual_fund'): PortfolioAsset
    {
        return new PortfolioAsset([
            'name' => $name, 'asset_type' => $type, 'quantity' => 1,
            'current_value' => $current, 'invested_value' => $invested, 'profit_loss' => $current - $invested,
            // A stored level word on purpose: the report must not print it.
            'risk_score' => $score, 'risk_level' => $score < 30 ? 'LOW' : 'MEDIUM',
            'meta' => ['classification' => [
                'basis' => $basis, 'category' => $category, 'asset_class' => $class,
                'equity_share' => $equityShare, 'amfi_category' => $amfi,
            ]],
        ]);
    }

    private function stock(string $name, float $current, float $invested, array $stockRisk): PortfolioAsset
    {
        $live = $stockRisk['source'] === AssetRiskScorer::SOURCE_LIVE;
        $score = $live ? ['Low' => 50, 'Medium' => 65, 'High' => 80][$stockRisk['risk_level']] : 65;

        return new PortfolioAsset([
            'name' => $name, 'asset_type' => 'stock', 'quantity' => 1,
            'current_value' => $current, 'invested_value' => $invested, 'profit_loss' => $current - $invested,
            'risk_score' => $score, 'risk_level' => $score >= 70 ? 'HIGH' : 'MEDIUM',
            'meta' => ['stock_risk' => $stockRisk + ['confidence' => 0.9, 'stale' => false, 'as_of_date' => '2026-12-01']],
        ]);
    }

    /**
     * 1,00,000 in all: equity 45,000 (small cap 30,000, flexi cap 5,000, three
     * stocks 10,000), debt 25,000, hybrid 20,000 (counted at half), gold 10,000.
     * Equity exposure 45 + 10 = 55%. No holding below cost, no flag raised.
     */
    private function holdings(): Collection
    {
        return new Collection([
            $this->fund('Example Small Cap Fund', 30000, 25000, 63, 'equity', 1.0, 'Equity Scheme - Small Cap Fund'),
            $this->fund('Example Corporate Bond Fund', 25000, 23000, 22, 'debt', 0.0, 'Debt Scheme - Corporate Bond Fund'),
            $this->fund('Example Balanced Advantage Fund', 20000, 18000, 45, 'hybrid', 0.5, 'Hybrid Scheme - Dynamic Asset Allocation or Balanced Advantage'),
            $this->fund('Example Gold ETF', 10000, 8000, 45, 'commodity', 0.0, 'Exchange Traded Funds (ETFs) - Gold ETF', type: 'etf'),
            $this->fund('Example Flexi Cap Fund', 5000, 4000, 55, 'equity', 1.0, null, basis: 'name', category: 'flexi_cap'),
            $this->stock('Example Industries Ltd', 4000, 3500, ['source' => AssetRiskScorer::SOURCE_FALLBACK_UNAVAILABLE, 'risk_level' => null, 'volatility' => null]),
            $this->stock('Example Bank Ltd', 3000, 2800, ['source' => AssetRiskScorer::SOURCE_LIVE, 'risk_level' => 'Low', 'volatility' => 18.4]),
            $this->stock('Example Tech Ltd', 3000, 2900, ['source' => AssetRiskScorer::SOURCE_LIVE, 'risk_level' => 'High', 'volatility' => 52.1]),
        ]);
    }

    /** A RiskScore built the way ProcessPortfolioFile stores one. */
    private function scoreFor(Collection $assets): RiskScore
    {
        $result = (new PortfolioRiskCalculator)->calculate($assets, 1.0);

        return new RiskScore([
            'score' => $result['score'], 'volatility' => $result['volatility'], 'drawdown' => $result['drawdown'],
            'meta' => array_merge($result['meta'], ['next_action' => $result['next_action'], 'risk_flags' => $result['risk_flags']]),
        ]);
    }

    private function render(Collection $assets, ?RiskScore $score = null): string
    {
        return view('reports.risk-report', [
            'portfolio' => null,
            'riskScore' => $score ?? $this->scoreFor($assets),
            'assets' => $assets,
            'file' => new PortfolioFile(['original_name' => 'holdings.csv']),
        ])->render();
    }

    private static function text(string $html): string
    {
        return trim((string) preg_replace('/[\s\x{A0}]+/u', ' ', html_entity_decode(strip_tags($html))));
    }

    /**
     * No riskometer word anywhere in this HTML. Tags become spaces here, so a
     * word in one cell cannot hide against the next cell: strip_tags alone
     * turns "<td>MEDIUM</td><td>63</td>" into "MEDIUM63", where \b finds no word.
     */
    private function assertNoRiskometerWords(string $html, string $where, string $pattern = self::RISKOMETER_WORDS): void
    {
        $spaced = self::text((string) preg_replace('/<[^>]*>/', ' ', $html));

        $this->assertDoesNotMatchRegularExpression($pattern, $spaced, "riskometer word in {$where}");
    }

    /** The HTML between a heading and the next closing tag that ends its block. */
    private static function sectionHtml(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        self::assertNotFalse($start, "Section '{$from}' not found");

        return substr($html, $start, strpos($html, $to, $start) - $start);
    }

    /** The same section as text. */
    private static function section(string $html, string $from, string $to): string
    {
        return self::text(self::sectionHtml($html, $from, $to));
    }

    /** One holding's row in the holdings table, by name. */
    private static function row(string $html, string $name): string
    {
        $start = strpos($html, $name, (int) strpos($html, 'Portfolio Holdings'));
        self::assertNotFalse($start, "Row '{$name}' not found");

        return self::text(substr($html, $start, strpos($html, '</tr>', $start) - $start));
    }

    // ─── 1. holding rows: no riskometer words ────────────────────────────

    public function test_holding_rows_print_no_riskometer_level_words(): void
    {
        $assets = $this->holdings();
        // Caveats that used to sit in the level column must not bring a level word back.
        $assets[6]->meta = array_replace_recursive($assets[6]->meta, ['stock_risk' => ['confidence' => 0.5, 'stale' => true]]);

        $tableHtml = self::sectionHtml($this->render($assets), 'Portfolio Holdings', '</table>');
        $table = self::text($tableHtml);

        $this->assertNoRiskometerWords($tableHtml, 'the holdings table');
        $this->assertStringNotContainsString('Level', $table);
        $this->assertStringContainsString('Limited underlying data', $table);
        $this->assertStringContainsString('Data may be outdated', $table);
    }

    public function test_a_fund_row_shows_its_number_and_its_amfi_category_or_the_name_it_was_classified_by(): void
    {
        $html = $this->render($this->holdings());

        $this->assertStringEndsWith('63 AMFI: Small Cap Fund', self::row($html, 'Example Small Cap Fund'));
        $this->assertStringEndsWith('45 AMFI: Gold ETF', self::row($html, 'Example Gold ETF'));
        $this->assertStringEndsWith('45 AMFI: Dynamic Asset Allocation or Balanced Advantage', self::row($html, 'Example Balanced Advantage Fund'));
        $this->assertStringEndsWith('22 AMFI: Corporate Bond Fund', self::row($html, 'Example Corporate Bond Fund'));
        $this->assertStringEndsWith('55 Flexi cap (classified by name)', self::row($html, 'Example Flexi Cap Fund'));
    }

    public function test_a_probable_amfi_match_says_so(): void
    {
        $asset = $this->fund('Example Midcap Fund', 1000, 900, 60, 'equity', 1.0, 'Equity Scheme - Mid Cap Fund', basis: 'amfi_probable');

        $this->assertSame('AMFI: Mid Cap Fund (probable match)', ReportBreakdown::holdingBasis($asset));
    }

    public function test_sebi_category_names_are_printed_as_they_are_even_when_they_contain_low_or_medium(): void
    {
        // "Low Duration Fund" is SEBI's name for the category, not a level.
        $asset = $this->fund('Example Low Duration Fund', 1000, 990, 15, 'debt', 0.0, 'Debt Scheme - Low Duration Fund');

        $this->assertSame('AMFI: Low Duration Fund', ReportBreakdown::holdingBasis($asset));
    }

    // ─── 3. stocks ───────────────────────────────────────────────────────

    public function test_a_stock_that_was_not_classified_says_so_instead_of_a_bare_65(): void
    {
        $row = self::row($this->render($this->holdings()), 'Example Industries Ltd');

        // The P&L cell (+₹500.00) comes straight before it: no number in between.
        $this->assertStringEndsWith('+₹500.00 Not individually scored (stock default 65)', $row);
        $this->assertStringNotContainsString('by type', $row);
    }

    public function test_a_classified_stock_shows_its_volatility_band_as_the_basis(): void
    {
        $html = $this->render($this->holdings());

        $this->assertStringEndsWith('50 Volatility 18.4% a year (under 25%)', self::row($html, 'Example Bank Ltd'));
        $this->assertStringEndsWith('80 Volatility 52.1% a year (45% or more)', self::row($html, 'Example Tech Ltd'));

        $middle = $this->stock('Example Steel Ltd', 1000, 900, ['source' => AssetRiskScorer::SOURCE_LIVE, 'risk_level' => 'Medium', 'volatility' => 31.0]);
        $this->assertSame('Volatility 31% a year (25% to under 45%)', ReportBreakdown::holdingBasis($middle));

        // The band alone when the service gave no figure.
        $noFigure = $this->stock('Example Cement Ltd', 1000, 900, ['source' => AssetRiskScorer::SOURCE_LIVE, 'risk_level' => 'Medium', 'volatility' => null]);
        $this->assertSame('Volatility 25% to under 45% a year', ReportBreakdown::holdingBasis($noFigure));

        // A stored live row with no band keeps its number and says only where it came from.
        $noBand = $this->stock('Example Paper Ltd', 1000, 900, ['source' => AssetRiskScorer::SOURCE_LIVE, 'risk_level' => 'Low', 'volatility' => null]);
        $noBand->meta = ['stock_risk' => ['source' => AssetRiskScorer::SOURCE_LIVE]];
        $this->assertSame('Scored from market data', ReportBreakdown::holdingBasis($noBand));
    }

    // ─── 1. page one: number, equity exposure, riskometer note ───────────

    public function test_page_one_shows_the_number_and_equity_exposure_and_no_band_word(): void
    {
        $html = $this->render($this->holdings());
        $tilesHtml = self::sectionHtml($html, '<table class="summary-table">', '</table>');
        $tiles = self::text($tilesHtml);

        $this->assertStringContainsString('Equity exposure 55.0%', $tiles);
        $this->assertStringNotContainsString('Risk Level', $tiles);
        $this->assertNoRiskometerWords($tilesHtml, 'the page-one tiles');
        $this->assertStringContainsString(ReportBreakdown::RISKOMETER_NOTE, self::text($html));
    }

    // ─── 2. score breakdown ──────────────────────────────────────────────

    public function test_the_breakdown_states_the_asset_mix_and_the_equity_exposure_the_score_used(): void
    {
        $breakdown = self::section($this->render($this->holdings()), 'Score Breakdown', '</table>');

        $this->assertStringContainsString('Asset mix by current value: Equity 45.0% · Debt 25.0% · Hybrid 20.0% · Commodity 10.0% · Other 0.0%', $breakdown);
        $this->assertStringContainsString('Equity exposure used in the score: 55.0% (hybrid funds counted at the midpoint of their SEBI equity range)', $breakdown);
        $this->assertStringContainsString('Largest holding: 30.0% of portfolio value (Example Small Cap Fund) · 8 holdings', $breakdown);
    }

    public function test_assets_without_a_fund_classification_fall_into_the_mix_by_type(): void
    {
        $plain = fn (string $type, float $value) => new PortfolioAsset(['name' => $type, 'asset_type' => $type, 'current_value' => $value, 'risk_score' => 10]);

        $mix = ReportBreakdown::assetMix(new Collection([
            $plain('stock', 10), $plain('foreign_stock', 10), $plain('bond', 20), $plain('cash', 10),
            $plain('commodity', 10), $plain('crypto', 20), $plain('mutual_fund', 20),
        ]));

        $this->assertSame(['equity' => 20.0, 'debt' => 30.0, 'hybrid' => 0.0, 'commodity' => 10.0, 'other' => 40.0], $mix);
    }

    public function test_the_factor_points_add_up_to_the_stored_score(): void
    {
        $score = $this->scoreFor($this->holdings());
        $factors = ReportBreakdown::factors($score->meta);

        $this->assertSame(['Holding risk', 'Concentration', 'Equity exposure', 'Loss against cost'], array_column($factors['rows'], 'label'));
        $this->assertEqualsWithDelta(1.0, array_sum(array_column($factors['rows'], 'weight')), 1e-9);
        $this->assertEqualsWithDelta((float) $score->score, $factors['total'] * $factors['multiplier'], 0.01);

        $table = self::section($this->render($this->holdings(), $score), 'Score Breakdown', '</table>');
        foreach (['Holding risk', 'Concentration', 'Equity exposure', 'Loss against cost', '30%', '25%', '20%'] as $expected) {
            $this->assertStringContainsString($expected, $table);
        }
    }

    public function test_the_weights_printed_are_the_weights_the_calculator_uses(): void
    {
        $rows = ReportBreakdown::factors($this->scoreFor($this->holdings())->meta)['rows'];

        $this->assertSame([
            PortfolioRiskCalculator::W_COMPOSITION, PortfolioRiskCalculator::W_CONCENTRATION,
            PortfolioRiskCalculator::W_EQUITY_RATIO, PortfolioRiskCalculator::W_DRAWDOWN,
        ], array_column($rows, 'weight'));
    }

    public function test_a_market_multiplier_other_than_one_is_stated(): void
    {
        $meta = $this->scoreFor($this->holdings())->meta;

        $this->assertNull(ReportBreakdown::factors($meta)['multiplier_line']);
        $this->assertSame('Sum of points × market multiplier 1.05', ReportBreakdown::factors(['market_multiplier' => 1.05] + $meta)['multiplier_line']);
    }

    public function test_a_score_stored_before_the_sub_scores_existed_prints_no_factor_table(): void
    {
        $this->assertNull(ReportBreakdown::factors(['risk_level' => 'MEDIUM']));
    }

    // ─── 4. observations ─────────────────────────────────────────────────

    public function test_with_no_flags_the_observations_state_the_breakdown_not_only_the_band(): void
    {
        $assets = $this->holdings();
        $score = $this->scoreFor($assets);
        $this->assertSame([], $score->meta['risk_flags'], 'fixture must raise no flag');

        $observations = self::section($this->render($assets, $score), 'Observations', 'Score Breakdown');

        $this->assertStringContainsString('Equity exposure is 55.0% of portfolio value; the largest holding is 30.0% (Example Small Cap Fund); 8 holdings.', $observations);
        $this->assertStringNotContainsString('band', $observations);
    }

    public function test_with_flags_the_flag_sentence_comes_first_then_the_facts_and_a_band_sentence_is_never_printed(): void
    {
        // Three equal holdings: concentration 33.3 → MODERATE_CONCENTRATION; fewer than 4 → LOW_DIVERSIFICATION.
        $assets = new Collection([
            $this->fund('Example Fund A', 25000, 20000, 55, 'equity', 1.0, 'Equity Scheme - Large Cap Fund'),
            $this->fund('Example Fund B', 25000, 20000, 22, 'debt', 0.0, 'Debt Scheme - Corporate Bond Fund'),
            $this->fund('Example Fund C', 25000, 20000, 45, 'hybrid', 0.5, 'Hybrid Scheme - Balanced Hybrid Fund'),
        ]);
        $score = $this->scoreFor($assets);
        $this->assertSame(['MODERATE_CONCENTRATION', 'LOW_DIVERSIFICATION'], $score->meta['risk_flags']);

        $lines = ReportBreakdown::observations($score->meta, ['name' => 'Example Fund A', 'share' => 100 / 3], 3);

        $this->assertSame([
            'The largest holding is 33.3% of portfolio value.',
            'Equity exposure is 50.0% of portfolio value; the largest holding is 33.3% (Example Fund A); 3 holdings.',
        ], $lines);

        $banded = ReportBreakdown::observations(['next_action' => 'Overall risk score is in the medium band (30 to below 70).', 'equity_ratio_pct' => 50.0], null, 2);
        $this->assertSame(['Equity exposure is 50.0% of portfolio value; 2 holdings.'], $banded);
    }

    // ─── report email ────────────────────────────────────────────────────

    public function test_the_report_email_shows_equity_exposure_and_the_note_and_no_band_word(): void
    {
        Storage::fake('portfolios');
        Storage::disk('portfolios')->put('reports/report.pdf', '%PDF-test');

        $user = User::factory()->create();
        $portfolio = Portfolio::create(['user_id' => $user->id, 'name' => 'Client A']);

        $assets = $this->holdings();
        foreach ($assets as $asset) {
            $asset->portfolio_id = $portfolio->id;
            $asset->buy_price = 0;
            $asset->current_price = 0;
            $asset->save();
        }

        $file = PortfolioFile::create([
            'user_id' => $user->id, 'portfolio_id' => $portfolio->id, 'original_name' => 'holdings.csv', 'stored_name' => 'h.csv',
            'path' => 'h.csv', 'mime_type' => 'text/csv', 'file_size' => 1, 'status' => PortfolioFile::STATUS_PROCESSED,
            'report_path' => 'reports/report.pdf',
        ]);
        $score = $this->scoreFor($assets);
        $score->fill(['user_id' => $user->id, 'portfolio_id' => $portfolio->id, 'generated_at' => now()])->save();

        $html = (new RiskReportMail($file, $score))->render();
        $text = self::text($html);

        $this->assertStringNotContainsString('Risk Level', $text);
        $this->assertNoRiskometerWords($html, 'the report email', '/\b(LOW|MEDIUM|HIGH)\b/');
        $this->assertStringContainsString('Equity exposure 55.0%', $text);
        $this->assertStringContainsString(ReportBreakdown::RISKOMETER_NOTE, $text);
        $this->assertStringContainsString('Observations: Equity exposure is 55.0% of portfolio value; the largest holding is 30.0% (Example Small Cap Fund); 8 holdings.', $text);
    }

    // ─── banned words over every new sentence ────────────────────────────

    public function test_no_new_report_text_is_prescriptive_or_uses_riskometer_words(): void
    {
        $assets = $this->holdings();
        $meta = $this->scoreFor($assets)->meta;
        $factors = ReportBreakdown::factors(['market_multiplier' => 1.05] + $meta);

        $text = implode("\n", [
            ReportBreakdown::RISKOMETER_NOTE,
            ReportBreakdown::assetMixLine(ReportBreakdown::assetMix($assets)),
            ReportBreakdown::equityExposureLine($meta),
            ...ReportBreakdown::observations($meta, ['name' => 'Example Fund', 'share' => 30.0], 8),
            ...array_column($factors['rows'], 'label'),
            ...array_column($factors['rows'], 'measures'),
            $factors['multiplier_line'],
            // Every basis a holding can show, apart from AMFI's own category names.
            ...$assets->filter(fn ($a) => ($a->meta['classification']['basis'] ?? null) !== 'amfi')->map(fn ($a) => ReportBreakdown::holdingBasis($a))->all(),
            ReportBreakdown::holdingBasis($this->stock('Example Steel Ltd', 1, 1, ['source' => AssetRiskScorer::SOURCE_LIVE, 'risk_level' => 'Medium', 'volatility' => 31.0])),
            ReportBreakdown::holdingBasis($this->stock('Example Cement Ltd', 1, 1, ['source' => AssetRiskScorer::SOURCE_LIVE, 'risk_level' => 'High', 'volatility' => null])),
            'Limited underlying data',
        ]);

        $this->assertDoesNotMatchRegularExpression(self::RISKOMETER_WORDS, $text);
        foreach (self::PRESCRIPTIVE as $word) {
            $this->assertDoesNotMatchRegularExpression('/\b'.$word.'\b/i', $text, "'{$word}' in new report text");
        }
    }
}
