<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mail\DailyRiskSignalMail;
use App\Models\ClientRiskProfile;
use App\Models\Portfolio;
use App\Models\PortfolioAsset;
use App\Models\RiskScore;
use App\Models\User;
use App\Services\ReportBreakdown;
use App\Services\RiskEngine\PortfolioRiskCalculator;
use App\Services\SampleReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Support\RiskometerWords;
use Tests\TestCase;

require_once __DIR__.'/../Support/SharedFixtures.php';

/**
 * Every surface outside the PDF shows RiskSignal's score the way the PDF
 * does since e0f77b7: the number, the equity exposure, and "Not the SEBI
 * riskometer" — never a Low / Medium / High label or a coloured level emoji,
 * which read as the riskometer. Observations are worked out when the page is
 * shown (ReportBreakdown::observations), so a stored band sentence is never
 * printed. All names and amounts are invented.
 */
class BandWordSurfacesTest extends TestCase
{
    use RefreshDatabase;

    private const BAND_SENTENCE = 'Overall risk score is in the medium band (30 to below 70).';

    private static function text(string $html): string
    {
        return trim((string) preg_replace('/[\s\x{A0}]+/u', ' ', html_entity_decode(strip_tags($html))));
    }

    private static function between(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        self::assertNotFalse($start, "'{$from}' not found");
        $end = strpos($html, $to, $start + strlen($from));
        self::assertNotFalse($end, "'{$to}' not found after '{$from}'");

        return substr($html, $start, $end - $start);
    }

    private function assertNoBandWords(string $html, string $where): void
    {
        // Tags become spaces here, so a word in one cell cannot hide against a number in the next ("MEDIUM</td><td>36").
        $spaced = self::text((string) preg_replace('/<[^>]*>/', ' ', $html));
        $this->assertDoesNotMatchRegularExpression(RiskometerWords::PATTERN, $spaced, "riskometer word on {$where}");

        foreach (RiskometerWords::LEVEL_EMOJI as $emoji) {
            $this->assertStringNotContainsString($emoji, $html, "level emoji on {$where}");
        }
    }

    private function holdings(Portfolio $portfolio): void
    {
        foreach ([['Example Equity Fund', 60000, 'equity', 1.0], ['Example Debt Fund', 40000, 'debt', 0.0]] as [$name, $value, $class, $share]) {
            PortfolioAsset::create([
                'portfolio_id' => $portfolio->id, 'name' => $name, 'asset_type' => 'mutual_fund', 'quantity' => 1,
                'buy_price' => 0, 'current_price' => 0, 'current_value' => $value, 'invested_value' => $value - 1000,
                'profit_loss' => 1000, 'risk_score' => $class === 'equity' ? 55 : 22, 'risk_level' => 'MEDIUM',
                'meta' => ['classification' => ['basis' => 'amfi', 'category' => 'x', 'asset_class' => $class, 'equity_share' => $share, 'amfi_category' => null]],
            ]);
        }
    }

    // ─── 1. landing page sample ──────────────────────────────────────────

    public function test_both_landing_samples_print_the_engine_result_and_no_band_word(): void
    {
        $sample = SampleReport::build();
        $html = $this->get('/')->assertOk()->getContent();

        $blocks = [
            'hero card' => self::between($html, '<!-- sample:hero -->', '<!-- /sample:hero -->'),
            'sample section' => self::between($html, 'id="sample-report"', '</section>'),
        ];

        foreach ($blocks as $where => $block) {
            $this->assertNoBandWords($block, $where);
            $text = self::text($block);

            $this->assertStringContainsStringIgnoringCase('Illustrative sample', $text, $where);
            $this->assertStringContainsString(number_format($sample['score'], 0).'/100', $text, $where);
            $this->assertStringContainsString('Equity exposure '.number_format($sample['equity_pct'], 1).'%', $text, $where);
            $this->assertStringContainsString(ReportBreakdown::RISKOMETER_NOTE, $text, $where);
            foreach ($sample['flag_lines'] as $line) {
                $this->assertStringContainsString($line, $text, $where);
            }
        }

        foreach ($sample['observations'] as $line) {
            $this->assertStringContainsString($line, self::text($blocks['sample section']));
        }
        $this->assertStringContainsString('Invented portfolio · not a real client', self::text($blocks['sample section']));
    }

    public function test_the_landing_sample_is_the_calculator_result_for_its_invented_holdings(): void
    {
        $sample = SampleReport::build();
        $result = (new PortfolioRiskCalculator)->calculate(SampleReport::holdings(), 1.0);

        $this->assertSame((float) $result['score'], $sample['score']);
        $this->assertSame((float) $result['meta']['equity_ratio_pct'], $sample['equity_pct']);
        // The marketing page names these three; a change to the engine that moves them should be seen here.
        $this->assertSame(['MODERATE_CONCENTRATION', 'EQUITY_HEAVY', 'MODERATE_DRAWDOWN'], $sample['flags']);
    }

    public function test_the_landing_sample_makes_no_database_query_and_no_http_call(): void
    {
        Http::preventStrayRequests();
        DB::enableQueryLog();

        SampleReport::build();
        $this->assertSame([], DB::getQueryLog(), 'building the sample queried the database');

        DB::flushQueryLog();
        $this->get('/')->assertOk();

        // Whatever else the page reads (plan prices, settings), nothing the engine could reach.
        foreach (DB::getQueryLog() as $query) {
            $this->assertDoesNotMatchRegularExpression('/portfolio|asset|risk_score|mf_scheme|market|fx_rate/i', $query['query']);
        }
    }

    // ─── 2. dashboard ────────────────────────────────────────────────────

    public function test_the_dashboard_names_the_client_and_shows_equity_exposure_and_facts_not_the_band(): void
    {
        $user = activeSubscriberUser();
        $portfolio = Portfolio::create(['user_id' => $user->id, 'name' => 'Client A']);
        $this->holdings($portfolio);
        RiskScore::create([
            'user_id' => $user->id, 'portfolio_id' => $portfolio->id, 'score' => 45.2, 'volatility' => 0, 'drawdown' => 0,
            'generated_at' => now(),
            'meta' => ['equity_ratio_pct' => 60.0, 'next_action' => self::BAND_SENTENCE, 'risk_flags' => [], 'risk_level' => 'MEDIUM'],
        ]);

        $cards = self::between($this->actingAs($user)->get(route('dashboard'))->assertOk()->getContent(), 'Portfolio Risk Score', 'Recent activity');
        $text = self::text($cards);

        $this->assertNoBandWords($cards, 'dashboard');
        $this->assertStringContainsString('Client A', $text);
        $this->assertStringContainsString('Equity exposure 60.0%', $text);
        $this->assertStringContainsString(ReportBreakdown::RISKOMETER_NOTE, $text);
        $this->assertStringContainsString('Equity exposure is 60.0% of portfolio value; the largest holding is 60.0% (Example Equity Fund); 2 holdings.', $text);
        $this->assertStringNotContainsString('band', $text);
    }

    public function test_the_dashboard_still_shows_a_flag_sentence_before_the_facts(): void
    {
        $user = activeSubscriberUser();
        $portfolio = Portfolio::create(['user_id' => $user->id, 'name' => 'Client A']);
        $this->holdings($portfolio);
        RiskScore::create([
            'user_id' => $user->id, 'portfolio_id' => $portfolio->id, 'score' => 80, 'volatility' => 0, 'drawdown' => 0,
            'generated_at' => now(),
            'meta' => ['equity_ratio_pct' => 60.0, 'next_action' => 'Overall risk score is above 75 of 100.', 'risk_flags' => ['ELEVATED_OVERALL_RISK']],
        ]);

        $text = self::text($this->actingAs($user)->get(route('dashboard'))->getContent());

        $this->assertMatchesRegularExpression('/Overall risk score is above 75 of 100\. Equity exposure is 60\.0% of portfolio value/', $text);
    }

    // ─── 3. daily email ──────────────────────────────────────────────────

    public function test_the_daily_email_shows_the_number_equity_exposure_and_the_note_and_no_band_word(): void
    {
        $html = (new DailyRiskSignalMail(User::factory()->make(['name' => 'Asha Rao']), 36, 64.9, self::BAND_SENTENCE))->render();
        $text = self::text($html);

        $this->assertNoBandWords($html, 'daily email');
        $this->assertStringContainsString('Equity exposure 64.9%', $text);
        $this->assertStringContainsString(ReportBreakdown::RISKOMETER_NOTE, $text);
        $this->assertStringContainsString('Risk score 36/100', $text);
        $this->assertStringNotContainsString('band', $text);
    }

    public function test_the_daily_email_without_an_equity_figure_shows_a_dash(): void
    {
        $text = self::text((new DailyRiskSignalMail(User::factory()->make(), 36, null, ''))->render());

        $this->assertStringContainsString('Equity exposure —', $text);
    }

    public function test_risk_generate_hands_the_email_the_equity_exposure_it_stored(): void
    {
        Mail::fake();
        $user = activeSubscriberUser();
        $this->holdings(Portfolio::create(['user_id' => $user->id, 'name' => 'Client A']));

        $this->artisan('risk:generate')->assertExitCode(0);

        $stored = RiskScore::where('user_id', $user->id)->latest('id')->first()->meta['equity_ratio_pct'];
        $this->assertSame(60.0, (float) $stored);
        Mail::assertSent(DailyRiskSignalMail::class, fn ($mail) => $mail->equityExposure === (float) $stored);
    }

    // ─── 4. manage page ──────────────────────────────────────────────────

    public function test_the_manage_page_shows_a_neutral_score_and_no_band_word_or_emoji(): void
    {
        $user = activeSubscriberUser();
        Portfolio::create(['user_id' => $user->id, 'name' => 'Client A'])->forceFill(['risk_score' => 36, 'risk_level' => 'MEDIUM'])->save();
        Portfolio::create(['user_id' => $user->id, 'name' => 'Client B'])->forceFill(['risk_score' => 18, 'risk_level' => 'LOW'])->save();
        Portfolio::create(['user_id' => $user->id, 'name' => 'Client C']);

        $html = $this->actingAs($user)->get(route('portfolio.manage'))->assertOk()->getContent();
        $list = self::between($html, 'My Portfolios', '</main>');
        $text = self::text($list);

        $this->assertNoBandWords($list, 'manage page');
        $this->assertStringContainsString('Risk score 36/100', $text);
        $this->assertStringContainsString('Risk score 18/100', $text);
        $this->assertStringContainsString('No score yet', $text);
    }

    // ─── 5. client risk-profile page ─────────────────────────────────────

    public function test_the_risk_profile_page_states_the_questionnaire_score_with_its_scale_and_no_label(): void
    {
        $user = activeSubscriberUser();
        $portfolio = Portfolio::create(['user_id' => $user->id, 'name' => 'Client A']);
        ClientRiskProfile::create([
            'portfolio_id' => $portfolio->id, 'time_horizon' => 2, 'income_stability' => 2, 'drawdown_reaction' => 2,
            'emergency_savings' => 2, 'primary_goal' => 2, 'capacity_score' => 45,
        ]);

        $html = $this->actingAs($user)->get(route('portfolio.risk-profile.edit', $portfolio->id))->assertOk()->getContent();
        $banner = self::between($html, 'Current questionnaire score', '</div>');

        $this->assertSame(
            'Current questionnaire score: 45 of 100 (0 = the most cautious answer to every question, 100 = the most risk-accepting answer) — saving below will replace it.',
            self::text($banner),
        );
        $this->assertNoBandWords($banner, 'risk-profile banner');
    }

    // ─── 6. admin ────────────────────────────────────────────────────────

    public function test_the_admin_user_page_lists_a_portfolio_score_as_a_number(): void
    {
        $advisor = User::factory()->create();
        Portfolio::create(['user_id' => $advisor->id, 'name' => 'Client A'])->forceFill(['risk_score' => 36, 'risk_level' => 'MEDIUM'])->save();

        $html = $this->actingAs(adminUserFixture())->get("/admin/users/{$advisor->id}")->assertOk()->getContent();
        $row = self::between($html, 'Client A', '</tr>');

        $this->assertNoBandWords($row, 'admin portfolio row');
        $this->assertStringContainsString('36', self::text($row));
    }

    public function test_the_admin_user_page_renders_a_users_latest_risk_score_as_a_number(): void
    {
        // The card read $riskScore->level, but level() is a method: Eloquent
        // treated it as a relationship and threw, so the page 500'd for any
        // user with a score.
        $advisor = User::factory()->create();
        $portfolio = Portfolio::create(['user_id' => $advisor->id, 'name' => 'Client A']);
        RiskScore::create([
            'user_id' => $advisor->id, 'portfolio_id' => $portfolio->id, 'score' => 45.2, 'volatility' => 0, 'drawdown' => 0,
            'generated_at' => now(), 'meta' => ['risk_level' => 'MEDIUM'],
        ]);

        $html = $this->actingAs(adminUserFixture())->get("/admin/users/{$advisor->id}")->assertOk()->getContent();
        $card = self::between($html, 'Latest Risk Score', 'Support Actions');

        $this->assertNoBandWords($card, 'admin risk score card');
        $this->assertStringContainsString('45 / 100', self::text($card));
    }
}
