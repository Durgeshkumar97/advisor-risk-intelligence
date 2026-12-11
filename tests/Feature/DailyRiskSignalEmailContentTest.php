<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mail\DailyRiskSignalMail;
use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The daily email is descriptive only: score, equity exposure and a
 * disclaimer. (Dec 2026: it used to print a LOW / MEDIUM / HIGH band, which
 * reads as the SEBI riskometer; BandWordSurfacesTest checks it no longer does.) It must
 * carry no prescriptive language and no claims about current market
 * conditions — nothing in the system observes markets, and RiskSignal is not a
 * SEBI-registered Investment Adviser.
 */
class DailyRiskSignalEmailContentTest extends TestCase
{
    private const BANNED_TERMS = [
        'should',
        'consider',
        'recommend',
        'stay invested',
        'no action needed',
        'market',
        'this week',
    ];

    private function render(int $score, ?float $equity): string
    {
        $user = User::factory()->make(['name' => 'Asha Rao']);

        // A prescriptive next-action string is passed on purpose: the email
        // must not render it anywhere.
        $mail = new DailyRiskSignalMail($user, $score, $equity, 'You should consider rebalancing before the market moves.');

        return $mail->render();
    }

    public static function bands(): array
    {
        return [
            'debt heavy' => [18, 12.5],
            'mixed' => [47, 60.0],
            'equity heavy' => [82, 96.4],
            'no equity figure stored' => [40, null],
        ];
    }

    #[DataProvider('bands')]
    public function test_the_rendered_email_contains_no_banned_terms(int $score, ?float $equity): void
    {
        $html = mb_strtolower($this->render($score, $equity));

        foreach (self::BANNED_TERMS as $term) {
            $this->assertStringNotContainsString($term, $html, "Rendered email (score {$score}) contains \"{$term}\".");
        }
    }

    #[DataProvider('bands')]
    public function test_the_rendered_email_still_delivers_score_equity_exposure_and_disclaimer(int $score, ?float $equity): void
    {
        $html = $this->render($score, $equity);

        $this->assertStringContainsString((string) $score, $html);
        $this->assertStringContainsString($equity === null ? '—' : number_format($equity, 1).'%', $html);
        $this->assertStringContainsString('It is not investment advice', $html);
        $this->assertStringContainsString('not registered as an Investment Adviser under SEBI regulations', $html);
        $this->assertStringContainsString('prices are not refreshed daily', $html);
    }

    #[DataProvider('bands')]
    public function test_the_rendered_email_links_to_the_setting_that_stops_it(int $score, ?float $equity): void
    {
        $html = $this->render($score, $equity);

        $this->assertMatchesRegularExpression(
            '#<a\s[^>]*href="'.preg_quote(route('profile.edit'), '#').'"[^>]*>\s*Unsubscribe\s*</a>#i',
            $html,
            "Rendered email (score {$score}) has no unsubscribe link to the profile settings page.",
        );
    }

    public function test_the_template_source_contains_no_banned_terms(): void
    {
        $source = mb_strtolower(file_get_contents(resource_path('views/emails/daily-risk-signal.blade.php')));

        foreach (self::BANNED_TERMS as $term) {
            $this->assertStringNotContainsString($term, $source, "Template source contains \"{$term}\".");
        }
    }
}
