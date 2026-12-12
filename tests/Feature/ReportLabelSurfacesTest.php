<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\PortfolioFile;
use App\Models\RiskScore;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\Support\RiskometerWords;
use Tests\TestCase;

/**
 * The remaining places a reader meets these terms: the onboarding page, and
 * the report's market box, which states which day's market it is, the market
 * score and the multiplier, and prints no severity word and no advice.
 */
class ReportLabelSurfacesTest extends TestCase
{
    use RefreshDatabase;

    public function test_onboarding_describes_the_risk_score_as_a_risk_score(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('onboarding'))
            ->assertOk()
            ->assertSee('Portfolio risk score 0–100')
            ->assertDontSee('volatility score');
    }

    /** @param array<string, mixed> $overrides */
    private function marketBoxHtml(array $overrides = []): string
    {
        $html = view('reports.risk-report', [
            'portfolio' => null,
            'riskScore' => new RiskScore(['score' => 45.0, 'volatility' => 1, 'drawdown' => 1, 'meta' => ['market_context' => array_merge([
                'date' => '2026-08-19', 'score' => 62, 'score_smooth' => 60, 'label' => 'HIGH', 'warning_severity' => 'EXTREME',
                // The producer's own wording: advice, which the report must not print.
                'warning_text' => 'Maximum caution. Avoid new equity exposure. Suitable for high risk tolerance clients only.',
                'vol_regime' => 'HIGH', 'dd_regime' => 'SEVERE', 'market_regime' => 'BEAR', 'multiplier_used' => 1.15,
            ], $overrides)]]),
            'assets' => new Collection,
            'file' => new PortfolioFile(['original_name' => 'h.csv']),
        ])->render();

        $start = strpos($html, 'Market Risk Context');
        $this->assertNotFalse($start, 'market box not found');

        return substr($html, $start, strpos($html, '</div>', strpos($html, 'action-box', $start)) - $start);
    }

    /** Tags become spaces, so a word cannot hide against its neighbour. */
    private static function spacedText(string $html): string
    {
        return trim((string) preg_replace('/[\s\x{A0}]+/u', ' ', html_entity_decode((string) preg_replace('/<[^>]*>/', ' ', $html))));
    }

    public function test_the_market_box_states_the_snapshot_date_its_score_and_the_multiplier_and_nothing_else(): void
    {
        // A snapshot weeks old must not read as today's market, so the date is always there.
        $this->assertStringEndsWith(
            'Market data as of 2026-08-19. Market score: 62/100. Market multiplier applied to the portfolio score: 1.15.',
            self::spacedText($this->marketBoxHtml()),
        );
        $this->assertStringEndsWith('Market score: 62/100.', self::spacedText($this->marketBoxHtml(['multiplier_used' => null])));
    }

    public function test_the_market_box_prints_no_riskometer_word_regime_advice_or_severity_colour(): void
    {
        $html = $this->marketBoxHtml();
        $text = self::spacedText($html);

        $this->assertDoesNotMatchRegularExpression(RiskometerWords::PATTERN, $text);
        $this->assertDoesNotMatchRegularExpression('/\b(extreme|mild|severe|bull|bear|transition|avoid|caution|reduce|review|hold|suitable)\b/i', $text);
        $this->assertStringNotContainsString('style=', $html, 'the box is coloured by severity');
        $this->assertSame($html, $this->marketBoxHtml(['label' => 'LOW', 'warning_severity' => 'LOW', 'warning_text' => 'Stay invested.', 'vol_regime' => 'LOW', 'dd_regime' => 'MILD', 'market_regime' => 'BULL']));
    }
}
