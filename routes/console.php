<?php

/*
|--------------------------------------------------------------------------
| Console Routes
|--------------------------------------------------------------------------
|
| The schedule is in bootstrap/app.php.
|
| market-risk:sync is deliberately NOT scheduled. It reads a CSV (see
| market_risk_csv_path in config/risk.php) that nothing produces: the job that
| would write it was never deployed, so the command failed every day and each
| failure was reported to Sentry. Reports are unaffected: with no snapshot,
| scoring uses RISK_MARKET_MULTIPLIER, as it always has.
|
| The command still works by hand. Schedule it again once something delivers
| the CSV daily, in bootstrap/app.php with the other commands.
|
*/
