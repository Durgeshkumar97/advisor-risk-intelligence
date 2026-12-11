<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class DailyRiskSignalMail extends Mailable
{
    use SerializesModels;

    public $user;

    public $riskScore;

    /** Equity exposure used in the score, 0–100, or null when not stored. */
    public ?float $equityExposure;

    public $nextAction;

    public function __construct($user, $riskScore, ?float $equityExposure, $nextAction)
    {
        $this->user = $user;
        $this->riskScore = $riskScore;
        $this->equityExposure = $equityExposure;
        $this->nextAction = $nextAction;
    }

    public function build()
    {
        return $this
            ->subject('Your daily risk score: latest upload')
            ->view('emails.daily-risk-signal');
    }
}
