<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * The SEBI riskometer's level words, and the coloured level emoji RiskSignal
 * used to print beside its own score. RiskSignal's 0–100 score is not the
 * riskometer, so no reader-facing surface labels it with these.
 *
 * Shared by ReportTrustTest (PDF, report email) and BandWordSurfacesTest
 * (landing page, dashboard, daily email, manage page, risk profile, admin).
 */
final class RiskometerWords
{
    /** Whole words, any case. */
    public const PATTERN = '/\b(very high|high|moderately high|moderate|medium|low to moderate|low)\b/i';

    /** 🔴 🟡 🟢 */
    public const LEVEL_EMOJI = ["\u{1F534}", "\u{1F7E1}", "\u{1F7E2}"];
}
