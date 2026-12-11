<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ProcessPortfolioFile;
use App\Models\Portfolio;
use App\Models\PortfolioAsset;
use App\Models\PortfolioFile;
use App\Models\RiskScore;
use App\Models\User;
use App\Services\StockRiskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BrokerExportFixtures as Fixtures;
use Tests\Support\FixedFxRate;
use Tests\TestCase;

/**
 * Regression guard for the US-dollar phase: an upload that is entirely in
 * rupees must produce exactly the rows, score and report it produced before
 * that phase existed — whether or not an exchange rate is on file.
 *
 * The expected values below were recorded from the code as it stood before
 * the phase (main at 6a40e82), not derived from the current code.
 *
 * One deliberate change since: in Oct 2026 the default market multiplier went
 * from 1.05 to 1.0 (neutral). The rows are untouched. In the score only what
 * the multiplier produces moved: score 30.82 → 29.35, market_multiplier
 * 1.05 → 1, and — because 29.35 is under the LOW threshold of 30 — risk_level
 * MEDIUM → LOW with the matching next_action sentence. Every factor score is
 * as recorded.
 *
 * And one change of wording, also Oct 2026: the low-band next_action sentence
 * went from "Overall risk sits in the low band, and the current allocation
 * appears balanced." to "Overall risk score is in the low band (below 30)."
 * No number moved.
 *
 * And one change to a holding's score, also Oct 2026: mid-cap keyword now
 * matches 'Midcap' as one word; the fixture's 39% midcap fund scores 57, not
 * 45. That one row's risk_score is re-recorded in the rows, and the portfolio
 * score goes 29.35 → 30.77 (composition 35.81 → 40.54, volatility
 * 14.93 → 20.07), which is back over the LOW threshold of 30: risk_level
 * LOW → MEDIUM, with the medium-band next_action sentence.
 *
 * And one change to the concentration factor, Oct 2026 (audit D2-01): it is
 * now 100 × (0.5 × HHI + 0.5 × largest share), not a 1/n-normalised HHI.
 * Holdings 55,000 / 64,000 / 43,500 of 1,62,500: HHI = 9013.25 / 26406.25 =
 * .3413, largest share = 64,000 / 1,62,500 = .3938, so concentration
 * 1.2 → 100 × (.17066 + .19692) = 36.76 and the score 30.77 → 39.66
 * (+35.56 × 0.25 = +8.89). That crosses 30, so MODERATE_CONCENTRATION is
 * raised and the next_action sentence follows it; meta gains top_holding_pct.
 * That sentence, and the flag row, state the largest holding's share (39.4%)
 * rather than calling the portfolio "concentrated".
 * The report differs only in the score (31 → 40), that sentence and one added
 * flag row. Rows and every other factor score are as recorded.
 */
class RupeeRegressionTest extends TestCase
{
    use RefreshDatabase;

    private const ROWS_BEFORE = '[{"name":"Example Bluechip Fund Direct Growth","asset_type":"mutual_fund","symbol":null,"isin":"INF000TEST01","quantity":"1234.5670","buy_price":"40.50","current_price":"44.55","invested_value":"50000.00","current_value":"55000.00","profit_loss":"5000.00","risk_score":"40.00","risk_level":"MEDIUM","meta":{"source_file_id":1,"invested_value_source":"file","classification":{"basis":"name","category":"large_cap","asset_class":"equity","equity_share":1,"amfi_category":null}}},{"name":"Example Midcap Opportunities Fund Direct Growth","asset_type":"mutual_fund","symbol":null,"isin":"INF000TEST02","quantity":"812.3450","buy_price":"73.86","current_price":"78.78","invested_value":"60000.00","current_value":"64000.00","profit_loss":"4000.00","risk_score":"57.00","risk_level":"MEDIUM","meta":{"source_file_id":1,"invested_value_source":"file","classification":{"basis":"name","category":"mid_cap","asset_class":"equity","equity_share":1,"amfi_category":null}}},{"name":"Example Liquid Fund Direct Growth","asset_type":"mutual_fund","symbol":null,"isin":"INF000TEST03","quantity":"12.5000","buy_price":"3200.00","current_price":"3480.00","invested_value":"40000.00","current_value":"43500.00","profit_loss":"3500.00","risk_score":"17.00","risk_level":"LOW","meta":{"source_file_id":1,"invested_value_source":"file","classification":{"basis":"name","category":"liquid","asset_class":"debt","equity_share":0,"amfi_category":null}}}]';

    private const SCORE_BEFORE = '{"score":"39.66","volatility":"20.07","drawdown":"0.00","meta":{"composition_score":40.54,"concentration_score":36.76,"equity_ratio_score":73.23,"drawdown_score":0,"equity_ratio_pct":73.2,"hhi":0.3413,"top_holding_pct":39.4,"asset_count":3,"dominant_asset_type":"mutual_fund","total_invested":150000,"total_current":162500,"market_multiplier":1,"risk_flags":["MODERATE_CONCENTRATION","LOW_DIVERSIFICATION"],"risk_level":"MEDIUM","stock_risk_fallback_count":0,"calculator_version":"portfolio-risk-calculator-v1","trigger":"file_upload","next_action":"The largest holding is 39.4% of portfolio value."}}';

    /**
     * The rendered report. Unlike the rows and score above, this is NOT the
     * pre-US-dollar value any more: it is re-recorded whenever the report
     * template is changed on purpose. History:
     *   f030a6fa…25a4  main at 6a40e82, before the US-dollar phase
     *   62dbe31d…e894  page one: "Largest holding" and "Gain / loss vs cost" tiles
     *   55969888…ee40  risk flags printed as sentences
     *   ad248915…87ae  asset types printed as labels
     *   c31fb733…32ec  each score says where it came from, plus the "Risk scores:" line
     *   d66b1ac7…a957  neutral market multiplier: score 31 → 29, level MEDIUM → LOW, observation sentence
     *   be7e2530…c33a  observation states the band only: "…in the low band (below 30)."
     *   bf9b9249…53f6  mid-cap keyword now matches 'Midcap' as one word; the fixture's 39% midcap fund scores 57, not 45
     *   46eee952…8628  disclaimer replaced: what the report is and is not; no "educational"; SEBI IA and RA
     *   546e6ffd…88c3  footer: "Contains client portfolio data — handle as confidential." (no "named recipient")
     *   be2704b0…bd85  fund holdings carry a classification; sub-label "classified by name" (was "by name"), summary line "classified by the fund's name" (was "estimated from")
     *   8eaf5050…609e concentration = 100 × (0.5 × HHI + 0.5 × largest share): score 31 → 40, observation sentence, one added "moderately concentrated" flag row
     *   91cf5527…7132  concentration stated as the holding-level fact: flag row and observation say "The largest holding is 39.4% of portfolio value"
     *   1be80df5…fa68  holding names bold, not weight 600 (dompdf fell back to Times); quantities without trailing zeros, Indian grouping (1234.5670 → 1,234.567). Money is formatted the Indian way too, but this fixture's amounts are five digits and print the same
     *   de6165a3…6c64  report trust fixes (Dec 2026): no riskometer-style level words — the "Risk Level" tile becomes "Equity exposure 73.2%", the holdings table loses its Level column and each score prints its basis ("AMFI: …" / "… (classified by name)"), a "Not the SEBI riskometer" note under the tiles, Observations state the facts after the flag sentence, and a new Score Breakdown section (asset mix, equity exposure, largest holding, the four factors with their weights). Rows and score unchanged
     */
    private const REPORT_SHA256 = 'de6165a37a6ebf8e150f43e7cf489b354d9cdca27f9c2cc2cd8c6a0692246c64';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-01 10:00:00');
        Storage::fake('portfolios');
        Mail::fake();
        config(['app.url' => 'https://risksignal.test']);

        $this->mock(StockRiskService::class)->shouldReceive('classifyBatch')->andReturn([]);
    }

    /** @return array{rows: string, score: string, report: string} */
    private function uploadGrowwExport(): array
    {
        $user = User::factory()->create();
        $portfolio = Portfolio::create(['user_id' => $user->id, 'name' => 'Client A']);

        $path = Storage::disk('portfolios')->path('uploads/groww.xlsx');
        @mkdir(dirname($path), 0777, true);
        Fixtures::growwMutualFundHoldings($path);

        $file = PortfolioFile::create([
            'user_id' => $user->id, 'portfolio_id' => $portfolio->id,
            'original_name' => 'groww.xlsx', 'stored_name' => 'groww.xlsx', 'path' => 'uploads/groww.xlsx',
            'mime_type' => 'application/octet-stream', 'file_size' => filesize($path),
            'status' => PortfolioFile::STATUS_PENDING,
        ]);

        ProcessPortfolioFile::dispatchSync($file);

        $this->assertSame(PortfolioFile::STATUS_PROCESSED, $file->fresh()->status);

        $columns = ['name', 'asset_type', 'symbol', 'isin', 'quantity', 'buy_price', 'current_price', 'invested_value', 'current_value', 'profit_loss', 'risk_score', 'risk_level', 'meta'];
        $assets = PortfolioAsset::where('portfolio_id', $portfolio->id)->orderByDesc('risk_score')->get();
        $riskScore = RiskScore::where('portfolio_id', $portfolio->id)->sole();

        // The view exactly as the job renders it into the PDF.
        $html = view('reports.risk-report', [
            'portfolio' => $portfolio->fresh(), 'riskScore' => $riskScore, 'assets' => $assets, 'file' => $file->fresh(),
        ] + (isset($file->fresh()->meta['client_sources']) ? ['clientSources' => $file->fresh()->meta['client_sources']] : []))->render();

        return [
            'rows' => json_encode(PortfolioAsset::where('portfolio_id', $portfolio->id)->orderBy('id')->get()->map->only($columns)->all()),
            'score' => json_encode(['score' => $riskScore->score, 'volatility' => $riskScore->volatility, 'drawdown' => $riskScore->drawdown, 'meta' => $riskScore->meta]),
            // Whitespace between tags carries no meaning in the PDF.
            'report' => hash('sha256', trim(preg_replace('/\s+/', ' ', $html))),
        ];
    }

    public function test_an_all_rupee_upload_gives_the_same_rows_score_and_report_as_before_the_us_dollar_phase(): void
    {
        $result = $this->uploadGrowwExport();

        $this->assertSame(self::ROWS_BEFORE, $result['rows']);
        $this->assertSame(self::SCORE_BEFORE, $result['score']);
        $this->assertSame(self::REPORT_SHA256, $result['report'], 'The rendered report of an all-rupee upload changed.');
    }

    public function test_having_an_exchange_rate_on_file_changes_nothing_for_an_all_rupee_upload(): void
    {
        app()->instance(\App\Contracts\FxRateProvider::class, new FixedFxRate);

        $result = $this->uploadGrowwExport();

        $this->assertSame(self::ROWS_BEFORE, $result['rows']);
        $this->assertSame(self::SCORE_BEFORE, $result['score']);
        $this->assertSame(self::REPORT_SHA256, $result['report']);
    }
}
