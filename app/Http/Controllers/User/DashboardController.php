<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\Portfolio;
use App\Models\PortfolioAsset;
use App\Models\PortfolioFile;
use App\Models\RiskScore;
use App\Models\Subscription;
use App\Services\ReportBreakdown;
use App\Services\ReportHeadline;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(): View
    {
        $user = Auth::user();

        $subscription = Subscription::with('plan')
            ->where('user_id', $user->id)
            ->latest()
            ->first();

        $plan = $subscription?->plan;
        $planName = $plan?->name ?? null;
        $monthlyClientLimit = $plan?->monthly_client_limit ?? 0;
        $monthlyClientCount = PortfolioFile::monthlyClientCount($user->id);
        $monthlyResetDate = now()->addMonthNoOverflow()->startOfMonth()->format('d M Y');
        $expiryDate = $subscription?->ends_at ?? $subscription?->trial_ends_at;

        $daysLeft = $subscription?->daysRemaining() ?? 0;

        $recentFiles = PortfolioFile::with('portfolio')
            ->where('user_id', $user->id)
            ->latest()
            ->take(5)
            ->get();

        // Skip rows risk:generate wrote for an account with no holdings. Until
        // 700716c it wrote one every day — the calculator's zero-asset result,
        // shown here as "0 / LOW RISK" to someone who had uploaded nothing. The
        // cron no longer writes them, but the old rows remain (nothing is
        // deleted), so they are excluded by their own marker instead.
        //
        // Only an explicit has_holdings=false is excluded. Upload-time scores
        // from ProcessPortfolioFile never set the key, so "absent" must still
        // count as a real score. Filtering in the query rather than after
        // first() matters: the latest ELIGIBLE row has to win, not the latest
        // row followed by a null.
        $risk = RiskScore::where('user_id', $user->id)
            ->where(fn ($q) => $q
                ->whereNull('meta->has_holdings')
                ->orWhere('meta->has_holdings', true))
            ->latest()
            ->first();

        $riskScore = $risk ? (float) $risk->score : null;
        $riskGeneratedAt = $risk?->generatedTimestamp();

        // How many equity holdings fell back to AssetRiskScorer's flat
        // category default because the live classifier was unreachable. Not an
        // error — a transparency note, so the advisor knows the score used
        // standard rather than enhanced classification.
        $stockRiskFallbackCount = (int) ($risk?->meta['stock_risk_fallback_count'] ?? 0);

        // The client this score belongs to, and the Observations, worked out
        // the way the PDF does (ReportBreakdown::observations): a stored
        // flag sentence first, then the facts — equity exposure, largest
        // holding, number of holdings. A stored band sentence ("…in the
        // medium band…") is never shown, and no Low / Medium / High label is
        // passed to the view: those read as the SEBI riskometer.
        $scoredPortfolio = $risk?->portfolio_id
            ? Portfolio::where('user_id', $user->id)->find($risk->portfolio_id)
            : null;
        $scoredAssets = $scoredPortfolio
            ? PortfolioAsset::where('portfolio_id', $scoredPortfolio->id)->get()
            : collect();

        $equityExposure = isset($risk?->meta['equity_ratio_pct']) ? (float) $risk->meta['equity_ratio_pct'] : null;
        $observations = $risk
            ? ReportBreakdown::observations($risk->meta ?? [], ReportHeadline::largestHolding($scoredAssets), $scoredAssets->count())
            : [];
        if ($observations === []) {
            $observations = ['Upload your portfolio to receive your first risk score.'];
        }

        $portfolios = Portfolio::where('user_id', $user->id)
            ->latest()
            ->get();

        return view('user.dashboard', [
            'user' => $user,
            'subscription' => $subscription,
            'planName' => $planName,
            'monthlyClientLimit' => $monthlyClientLimit,
            'monthlyClientCount' => $monthlyClientCount,
            'monthlyResetDate' => $monthlyResetDate,
            'expiryDate' => $expiryDate,
            'recentFiles' => $recentFiles,
            'daysLeft' => $daysLeft,
            'riskScore' => $riskScore,
            'equityExposure' => $equityExposure,
            'scoredPortfolioName' => $scoredPortfolio?->name,
            'riskGeneratedAt' => $riskGeneratedAt,
            'stockRiskFallbackCount' => $stockRiskFallbackCount,
            'observations' => $observations,
            'portfolios' => $portfolios,
        ]);
    }
}
