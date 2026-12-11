<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\PortfolioAsset;
use App\Models\PortfolioFile;
use App\Models\RiskScore;
use App\Services\RiskEngine\AssetRiskScorer;
use Illuminate\Support\Collection;

uses(\Tests\TestCase::class);

/**
 * Renders reports.risk-report directly with unsaved model instances — the
 * view only needs attribute access, not persistence, and the confidence/
 * stale indicators are meta-driven so no DB round trip is needed to verify
 * them.
 *
 * Dec 2026 (report trust fixes): the caveat read "Low confidence"; in a
 * holding's row "Low" reads as a SEBI riskometer level, so it now reads
 * "Limited underlying data", the words of the note above the table. The row
 * no longer prints the stored MEDIUM label, so the test checks the number
 * itself. The fixture carries source = live, as every stock with a
 * confidence from risk_service does.
 */
function renderRiskReport(array $assets, array $riskScoreOverrides = []): string
{
    $riskScore = new RiskScore(array_merge([
        'score' => 45.0,
        'volatility' => 18.5,
        'drawdown' => 12.0,
        'meta' => [],
    ], $riskScoreOverrides));

    $file = new PortfolioFile(['original_name' => 'holdings.csv']);

    return view('reports.risk-report', [
        'portfolio' => null,
        'riskScore' => $riskScore,
        'assets' => new Collection($assets),
        'file' => $file,
    ])->render();
}

function stockAsset(?float $confidence, bool $stale = false): PortfolioAsset
{
    return new PortfolioAsset([
        'name' => 'Reliance Industries',
        'asset_type' => 'stock',
        'symbol' => 'RELIANCE',
        'quantity' => 10,
        'current_value' => 25000,
        'profit_loss' => 1200,
        'risk_score' => 40,
        'risk_level' => 'MEDIUM',
        'meta' => [
            'stock_risk' => [
                'source' => AssetRiskScorer::SOURCE_LIVE,
                'risk_level' => 'Low',
                'volatility' => 21.0,
                'confidence' => $confidence,
                'stale' => $stale,
            ],
        ],
    ]);
}

it('shows no confidence indicator for a normally-confident holding', function () {
    $html = renderRiskReport([stockAsset(0.85)]);

    expect($html)->not->toContain('Limited underlying data');
    expect($html)->not->toContain('scored with limited');
});

it('flags a low-confidence holding without hiding or altering its score', function () {
    $html = renderRiskReport([stockAsset(0.55)]);

    expect($html)->toContain('Limited underlying data');
    expect($html)->toContain('scored with limited');
    // The score itself is still printed, unchanged — transparency, not a gate.
    expect($html)->toMatch('/>40<\/span><br>/');
    expect($html)->not->toContain('MEDIUM');
});

it('does not flag a holding exactly at the 0.70 confidence boundary', function () {
    $html = renderRiskReport([stockAsset(0.70)]);

    expect($html)->not->toContain('Limited underlying data');
});

it('flags a stale holding separately from a low-confidence one', function () {
    $html = renderRiskReport([stockAsset(0.9, stale: true)]);

    expect($html)->toContain('Data may be outdated');
    expect($html)->not->toContain('Limited underlying data');
});

it('does not error on a non-stock asset with no stock_risk meta', function () {
    $asset = new PortfolioAsset([
        'name' => 'Gold ETF',
        'asset_type' => 'commodity',
        'quantity' => 5,
        'current_value' => 8000,
        'profit_loss' => -200,
        'risk_score' => 20,
        'risk_level' => 'LOW',
        'meta' => [],
    ]);

    $html = renderRiskReport([$asset]);

    expect($html)->not->toContain('Limited underlying data');
    expect($html)->not->toContain('Data may be outdated');
});
