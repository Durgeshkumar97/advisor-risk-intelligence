<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<style>
body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #1e293b; margin: 0; padding: 0; }
.page { padding: 30px 36px; }

.header { margin-bottom: 20px; padding-bottom: 12px; border-bottom: 2px solid #1e40af; }
.brand { font-size: 20px; font-weight: 700; color: #1e40af; }
.brand-accent { color: #f59e0b; }
.report-title { font-size: 15px; font-weight: 700; margin-top: 4px; }
.report-meta { font-size: 9px; color: #64748b; margin-top: 3px; }

.summary-table { width: 100%; border-collapse: collapse; margin-bottom: 18px; }
.summary-table td { border: 1px solid #cbd5e1; padding: 12px; text-align: center; width: 25%; background: #f8fafc; }
.summary-label { font-size: 8px; text-transform: uppercase; letter-spacing: .06em; color: #64748b; font-weight: 700; display: block; margin-bottom: 5px; }
.summary-value { font-size: 22px; font-weight: 700; display: block; }
.summary-unit { font-size: 11px; font-weight: 400; }
.summary-note { font-size: 8px; font-weight: 400; color: #64748b; display: block; margin-top: 4px; }

.green { color: #16a34a; }
.red { color: #dc2626; }

.section-heading { font-size: 11px; font-weight: 700; color: #1e40af; margin: 14px 0 7px; padding: 4px 0 4px 8px; border-left: 3px solid #1e40af; }
.action-box { background: #eff6ff; border: 1px solid #93c5fd; padding: 8px 12px; font-size: 10px; color: #1d4ed8; margin-bottom: 14px; }
.flag-row { background: #fff7ed; border: 1px solid #fdba74; padding: 5px 10px; font-size: 9px; color: #c2410c; margin-bottom: 3px; }

.assets-table { width: 100%; border-collapse: collapse; font-size: 9px; margin-bottom: 18px; }
.assets-table th { background: #1e40af; color: #fff; text-align: left; padding: 5px 7px; font-size: 8px; text-transform: uppercase; letter-spacing: .06em; font-weight: 700; }
.assets-table td { padding: 5px 7px; border-bottom: 1px solid #e2e8f0; }
.assets-table tr.even td { background: #f8fafc; }

.data-note { font-size: 8px; line-height: 1.5; color: #94a3b8; margin: -8px 0 14px; }

.breakdown-table { width: 100%; border-collapse: collapse; font-size: 9px; margin-bottom: 14px; }
.breakdown-table th { text-align: left; padding: 4px 7px; font-size: 8px; text-transform: uppercase; letter-spacing: .06em; color: #64748b; border-bottom: 1px solid #cbd5e1; font-weight: 700; }
.breakdown-table td { padding: 4px 7px; border-bottom: 1px solid #e2e8f0; }
.breakdown-table tr.total td { font-weight: bold; border-bottom: none; }

.disclaimer { border: 1px solid #e2e8f0; background: #f8fafc; padding: 9px 12px; margin-top: 18px; font-size: 8px; line-height: 1.5; color: #64748b; }
.disclaimer-title { font-size: 8px; font-weight: 700; text-transform: uppercase; letter-spacing: .06em; color: #475569; margin-bottom: 3px; }

.footer { border-top: 1px solid #e2e8f0; padding-top: 10px; margin-top: 6px; font-size: 8px; color: #94a3b8; text-align: center; }
</style>
</head>
<body>
<div class="page">

<div class="header">
    <div class="brand">Risk<span class="brand-accent">Signal</span></div>
    <div class="report-title">Portfolio Risk Report</div>
    <div class="report-meta">
        Portfolio: {{ $portfolio?->name ?? $file->original_name }}
        &nbsp;&middot;&nbsp;
        Generated: {{ now()->format('d M Y, h:i A') }}
    </div>
</div>

@php
    $meta = $riskScore->meta ?? [];
    $largest = \App\Services\ReportHeadline::largestHolding($assets);
    $gainLoss = \App\Services\ReportHeadline::gainLoss($assets);
@endphp

<table class="summary-table">
    <tr>
        <td>
            <span class="summary-label">Risk Score</span>
            <span class="summary-value">{{ number_format($riskScore->score, 0) }}<span class="summary-unit">/100</span></span>
        </td>
        {{-- Equity exposure, not a band word: Low / Medium / High read as the
             SEBI riskometer, which this score is not (ReportBreakdown). --}}
        <td>
            <span class="summary-label">Equity exposure</span>
            @if(isset($meta['equity_ratio_pct']))
            <span class="summary-value">{{ number_format((float) $meta['equity_ratio_pct'], 1) }}<span class="summary-unit">%</span></span>
            <span class="summary-note">of portfolio value</span>
            @else
            <span class="summary-value">—</span>
            @endif
        </td>
        <td>
            <span class="summary-label">Largest holding</span>
            @if($largest)
            <span class="summary-value">{{ number_format($largest['share'], 1) }}<span class="summary-unit">%</span></span>
            <span class="summary-note">{{ $largest['name'] }}</span>
            @else
            <span class="summary-value">—</span>
            @endif
        </td>
        <td>
            <span class="summary-label">Gain / loss vs cost</span>
            @if($gainLoss['pct'] !== null)
            <span class="summary-value {{ round($gainLoss['pct'], 1) < 0 ? 'red' : 'green' }}">{{ \App\Services\ReportHeadline::signed($gainLoss['pct']) }}<span class="summary-unit">%</span></span>
            @if($gainLoss['counted'] < $gainLoss['total'])
            <span class="summary-note">on {{ $gainLoss['counted'] }} of {{ $gainLoss['total'] }} holdings</span>
            @endif
            @else
            <span class="summary-value">—</span>
            <span class="summary-note">cost not available</span>
            @endif
        </td>
    </tr>
</table>
<div class="data-note">{{ \App\Services\ReportBreakdown::RISKOMETER_NOTE }}</div>

@php
    $provenance = \App\Services\ReportProvenance::for($assets, $clientSources ?? null);
    $provenanceLines = array_filter([...$provenance['currency'], $provenance['staleness'], $provenance['valuation'], $provenance['sources'], $provenance['scores']]);
@endphp
@if($provenanceLines)
{{-- What this report was built from and how it was valued. Printed on the
     report itself because the report travels without the upload page. --}}
<div class="section-heading">How This Report Was Built</div>
<div class="action-box">
    @foreach($provenanceLines as $line)
    {{ $line }}<br>
    @endforeach
    @if($provenance['skipped'])
    Not included:
    @foreach($provenance['skipped'] as $skippedFile)
    <br>&#8226; {{ $skippedFile }}
    @endforeach
    @endif
</div>
@endif

@php $observations = \App\Services\ReportBreakdown::observations($meta, $largest, $assets->count()); @endphp
@if($observations)
<div class="section-heading">Observations</div>
<div class="action-box">
    @foreach($observations as $line)
    {{ $line }}@if(!$loop->last)<br>@endif
    @endforeach
</div>
@endif

@if($assets->isNotEmpty())
@php
    $factors = \App\Services\ReportBreakdown::factors($meta);
    $equityLine = \App\Services\ReportBreakdown::equityExposureLine($meta);
@endphp
{{-- The score's parts, each as a plain fact: the asset mix, the inputs to
     concentration, and the four factors with the weights the calculator
     applies (PortfolioRiskCalculator::W_*). Stored sub-scores only. --}}
<div class="section-heading">Score Breakdown</div>
<div class="action-box">
    {{ \App\Services\ReportBreakdown::assetMixLine(\App\Services\ReportBreakdown::assetMix($assets)) }}<br>
    @if($equityLine){{ $equityLine }}<br>@endif
    @if($largest)Largest holding: {{ number_format($largest['share'], 1) }}% of portfolio value ({{ $largest['name'] }}) &middot; @endif{{ $assets->count() }} {{ Str::plural('holding', $assets->count()) }}
</div>
@if($factors)
<table class="breakdown-table">
    <thead>
        <tr>
            <th>Factor</th>
            <th>What it measures</th>
            <th style="text-align:right;">Sub-score</th>
            <th style="text-align:right;">Weight</th>
            <th style="text-align:right;">Points</th>
        </tr>
    </thead>
    <tbody>
        @foreach($factors['rows'] as $row)
        <tr>
            <td style="font-weight:bold;">{{ $row['label'] }}</td>
            <td style="color:#64748b;">{{ $row['measures'] }}</td>
            <td style="text-align:right;">{{ number_format($row['score'], 1) }}</td>
            <td style="text-align:right;">{{ number_format($row['weight'] * 100, 0) }}%</td>
            <td style="text-align:right;">{{ number_format($row['points'], 1) }}</td>
        </tr>
        @endforeach
        @if($factors['multiplier_line'])
        <tr>
            <td colspan="4">{{ $factors['multiplier_line'] }}</td>
            <td style="text-align:right;">{{ number_format($factors['total'] * $factors['multiplier'], 1) }}</td>
        </tr>
        @endif
        <tr class="total">
            <td colspan="4">RiskSignal score (out of 100)</td>
            <td style="text-align:right;">{{ number_format((float) $riskScore->score, 1) }}</td>
        </tr>
    </tbody>
</table>
@endif
@endif

@php $fallbackCount = (int) ($riskScore->meta['stock_risk_fallback_count'] ?? 0); @endphp
@if($fallbackCount > 0)
{{-- Transparency note, deliberately styled as muted info rather than a
     warning: these stocks got the flat stock score, either because no stock
     classifier is configured or because the call failed for this run.
     ReportProvenance::stockFallbackNote() says which. Never hidden. --}}
<div class="data-note">
    {{ \App\Services\ReportProvenance::stockFallbackNote($fallbackCount) }}
</div>
@endif

@php
    $lowConfCount = $assets->filter(fn ($a) => ($a->meta['stock_risk']['confidence'] ?? 1.0) < 0.70)->count();
@endphp
@if($lowConfCount > 0)
{{-- Transparency note, not a gate: the score and its confidence are both
     shown to the IFA rather than withheld or adjusted. --}}
<div class="data-note">
    Note: {{ $lowConfCount }} {{ Str::plural('holding', $lowConfCount) }} scored with limited
    underlying data availability. Scores may vary as more data becomes available.
</div>
@endif

@if($portfolio?->clientRiskProfile)
<div class="section-heading">Client Risk Tolerance Comparison</div>
<div class="action-box">{{ $portfolio->clientRiskProfile->comparisonMessage((float) $riskScore->score) }}</div>
@endif

@if(!empty($riskScore->meta['market_context']))
@php $mkt = $riskScore->meta['market_context']; @endphp
<div class="section-heading">Market Risk Context</div>
<div class="action-box" style="border-left: 4px solid
    {{ $mkt['warning_severity'] === 'EXTREME' ? '#8e44ad' :
       ($mkt['warning_severity'] === 'HIGH'   ? '#dc2626' :
       ($mkt['warning_severity'] === 'MEDIUM' ? '#d97706' : '#16a34a')) }};
    background: {{ $mkt['warning_severity'] === 'EXTREME' ? '#f5f0ff' :
       ($mkt['warning_severity'] === 'HIGH'   ? '#fff1f0' :
       ($mkt['warning_severity'] === 'MEDIUM' ? '#fffbeb' : '#f0fdf4')) }};">
    <strong>
        Market Environment
        <span style="font-size:9px; font-weight:normal; color:#64748b;">
            &nbsp;&middot;&nbsp; as of {{ $mkt['date'] }}
        </span>
    </strong>
    &nbsp;
    <span style="font-size:10px; font-weight:700; color:
        {{ $mkt['warning_severity'] === 'EXTREME' ? '#8e44ad' :
           ($mkt['warning_severity'] === 'HIGH'   ? '#dc2626' :
           ($mkt['warning_severity'] === 'MEDIUM' ? '#d97706' : '#16a34a')) }}">
        {{ $mkt['label'] }}
    </span>
    <br>
    <span style="font-size:10px;">{{ $mkt['warning_text'] }}</span>
    <br>
    <span style="font-size:8px; color:#94a3b8; margin-top:4px; display:block;">
        Volatility: {{ $mkt['vol_regime'] }}
        &nbsp;&middot;&nbsp;
        Drawdown: {{ $mkt['dd_regime'] }}
        &nbsp;&middot;&nbsp;
        Trend: {{ $mkt['market_regime'] }}
        &nbsp;&middot;&nbsp;
        Market Score: {{ number_format($mkt['score'], 0) }}/100
    </span>
</div>
@endif

@if(!empty($riskScore->meta['risk_flags']))
<div class="section-heading">Risk Flags</div>
@foreach($riskScore->meta['risk_flags'] as $flag)
<div class="flag-row">&#8226; {{ \App\Services\ReportHeadline::flagLine((string) $flag, $largest['share'] ?? null, $assets->count()) }}</div>
@endforeach
@endif

@if($assets->isNotEmpty())
<div class="section-heading">Portfolio Holdings ({{ $assets->count() }} assets)</div>
<table class="assets-table">
    <thead>
        <tr>
            <th>Name</th>
            <th>Type</th>
            <th>Symbol / ISIN</th>
            <th style="text-align:right;">Qty</th>
            <th style="text-align:right;">Current Value</th>
            <th style="text-align:right;">P&amp;L</th>
            <th style="text-align:center;">Risk score &amp; basis</th>
        </tr>
    </thead>
    <tbody>
        @foreach($assets as $i => $asset)
        @php
            $plPositive = ($asset->profit_loss ?? 0) >= 0;
            $stockRisk = $asset->meta['stock_risk'] ?? null;
            $lowConfidence = $stockRisk && ($stockRisk['confidence'] ?? 1.0) < 0.70;
            $isStale = $stockRisk && ($stockRisk['stale'] ?? false);
            // A stock with no classification prints its basis in place of the number.
            $scored = !($asset->asset_type === 'stock' && ($stockRisk['source'] ?? null) !== \App\Services\RiskEngine\AssetRiskScorer::SOURCE_LIVE);
        @endphp
        <tr class="{{ $i % 2 === 1 ? 'even' : '' }}">
            {{-- bold, not 600: DejaVu Sans ships regular and bold only, and dompdf falls back to Times for any other weight. --}}
            <td style="font-weight:bold;">{{ $asset->name }}@if(!empty($asset->meta['fx_rate'])) <span style="font-weight:400;color:#64748b;">&middot; USD</span>@endif</td>
            <td style="color:#64748b;">{{ $asset->formattedAssetType() }}</td>
            <td style="color:#94a3b8;">{{ $asset->symbol ?: ($asset->isin ?: '—') }}</td>
            <td style="text-align:right;">{{ $asset->quantity !== null ? \App\Support\IndianFormat::quantity($asset->quantity) : '—' }}</td>
            <td style="text-align:right;">{{ $asset->current_value !== null ? \App\Support\IndianFormat::money($asset->current_value) : '—' }}@if(($asset->meta['value_basis'] ?? 'market') === 'cost')<br><span style="color:#64748b;">at cost</span>@endif</td>
            <td style="text-align:right;" class="{{ $plPositive ? 'green' : 'red' }}">
                {{ $asset->profit_loss !== null ? \App\Support\IndianFormat::money($asset->profit_loss, signed: true) : '—' }}
            </td>
            {{-- The number and where it came from; never a Low / Medium / High
                 label, which would read as the SEBI riskometer. --}}
            <td style="text-align:center;">
                @if($scored)<span style="font-weight:700;">{{ number_format($asset->risk_score, 0) }}</span><br>@endif
                <span style="color:#64748b;">{{ \App\Services\ReportBreakdown::holdingBasis($asset) }}</span>
                @if($lowConfidence)
                    <br><span style="color:#d97706;">&#9888; Limited underlying data</span>
                @endif
                @if($isStale)
                    <br><span style="color:#94a3b8;">Data may be outdated</span>
                @endif
            </td>
        </tr>
        @endforeach
    </tbody>
</table>
@endif

<div class="disclaimer">
    <div class="disclaimer-title">Important Disclaimer</div>
    @include('reports._disclaimer')
</div>

<div class="footer">
    Generated by RiskSignal &middot; {{ config('app.url') }} &middot; {{ now()->format('d M Y') }}
    &middot; Contains client portfolio data — handle as confidential.
</div>

</div>
</body>
</html>
