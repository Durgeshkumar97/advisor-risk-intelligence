<?php

use App\Support\ExceptionScrubber;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Sentry\Laravel\Integration;

// A stack trace otherwise holds the arguments of every call in it: in the log
// the start of each string, in Sentry the whole value. Either can be a client's
// name. Set here because php.ini differs between machines.
ini_set('zend.exception_ignore_args', '1');

return Application::configure(basePath: dirname(__DIR__))

    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )

    ->withMiddleware(function (Middleware $middleware): void {

        $middleware->alias([

            // Admin access
            'admin' => \App\Http\Middleware\AdminOnly::class,

            // SaaS subscription gates
            'paid' => \App\Http\Middleware\CheckSubscription::class,
            'active.sub' => \App\Http\Middleware\EnsureActiveSubscription::class,

        ]);

        $middleware->validateCsrfTokens(except: [
            'webhook/razorpay',
        ]);

    })

    ->withSchedule(function (Schedule $schedule): void {

        /*
        |--------------------------------------------------------------------------
        | QUEUE WORKER — runs every minute, stops when empty (shared hosting)
        |--------------------------------------------------------------------------
        */

        /*
        | withoutOverlapping() defaults to a 1440-minute (24h) mutex. Combined
        | with runInBackground(), the mutex is released by schedule:finish —
        | which never runs if the background process is SIGKILLed (an OOM kill
        | on shared hosting, or the ZIP-extraction timeout this file already
        | anticipates below). One killed worker therefore halted ALL queue
        | processing — portfolio parsing and payment fulfilment alike — for a
        | full day, silently. 5 minutes bounds that to a single missed cycle.
        |
        | Overlap at the boundary is safe: the database queue driver reserves
        | jobs, so a second worker cannot pick up one already in flight.
        */
        $schedule->command('queue:work --stop-when-empty --tries=3 --timeout=60')
            ->everyMinute()
            ->withoutOverlapping(5)
            ->runInBackground();

        /*
        |--------------------------------------------------------------------------
        | DAILY RISK SIGNAL DELIVERY
        |--------------------------------------------------------------------------
        */

        $schedule->command('risk:generate')
            ->dailyAt('08:00');

        /*
        |--------------------------------------------------------------------------
        | EXPIRE SUBSCRIPTIONS (just after midnight each day)
        |--------------------------------------------------------------------------
        */

        $schedule->command('subscriptions:expire')
            ->dailyAt('00:05');

        /*
        |--------------------------------------------------------------------------
        | PURGE SOFT-DELETED USERS PAST 30-DAY RETENTION (daily at 02:00)
        |--------------------------------------------------------------------------
        */

        $schedule->command('users:purge')
            ->dailyAt('02:00')
            ->withoutOverlapping();

        /*
        |--------------------------------------------------------------------------
        | EXPIRED QUARANTINE BATCHES (daily at 02:30)
        |--------------------------------------------------------------------------
        |
        | Deletes what storage:quarantine-orphans moved aside more than 7 days
        | ago, so that client data does not stay there because someone forgot.
        | It never moves anything: that is only ever done by hand.
        |
        */

        $schedule->command('storage:quarantine-orphans --delete-expired --apply')
            ->dailyAt('02:30')
            ->withoutOverlapping(10);

        /*
        |--------------------------------------------------------------------------
        | OLD FAILED JOBS (daily at 02:45, before the backup copies them)
        |--------------------------------------------------------------------------
        |
        | A failed job's payload can hold a set-password link with an email. After
        | 7 days it can no longer be retried; a payment that was not fulfilled is
        | still marked requires_review in the payments table.
        |
        */

        $schedule->command('queue:prune-failed --hours=168')
            ->dailyAt('02:45')
            ->withoutOverlapping(10);

        /*
        |--------------------------------------------------------------------------
        | DAILY DATABASE BACKUP (03:00 — off-peak, after risk:generate at 08:00
        | and away from queue:work's every-minute cycle)
        |--------------------------------------------------------------------------
        */

        $schedule->command('backup:database')
            ->dailyAt('03:00')
            ->withoutOverlapping();

        /*
        |--------------------------------------------------------------------------
        | STALE PENDING PAYMENTS CLEANUP (every 30 minutes)
        |--------------------------------------------------------------------------
        */

        $schedule->call(function (): void {

            // Razorpay orders expire after ~15-30 min; 60 min gives margin.
            // At 30 the sweep could mark a still-live checkout 'failed' before
            // the user finished paying. Fulfilment recovered either way — both
            // the browser-verify and webhook paths overwrite 'failed' → 'paid'
            // — but the payments table carried a misleading status history.
            \App\Models\Payment::query()
                ->where('status', 'pending')
                ->where('created_at', '<', now()->subMinutes(60))
                ->update(['status' => 'failed']);

        })->everyThirtyMinutes();

        /*
        |--------------------------------------------------------------------------
        | ORPHANED ZIP TEMP DIRECTORY CLEANUP (hourly)
        |--------------------------------------------------------------------------
        |
        | A queue timeout kills ProcessPortfolioFile's ZIP extraction via
        | SIGKILL, which skips its cleanup finally block — this sweeps up
        | anything left behind.
        |--------------------------------------------------------------------------
        */

        $schedule->command('portfolio:cleanup-temp-dirs')
            ->hourly();

        /*
        |--------------------------------------------------------------------------
        | AMFI SCHEME MASTER REFRESH (daily at 06:30)
        |--------------------------------------------------------------------------
        |
        | The app timezone is Asia/Kolkata and AMFI's NAV upload deadline is
        | 11 PM the previous evening, so by 06:30 the file is complete. The slot
        | is clear of the 02:00 / 03:00 jobs and ahead of risk:generate at 08:00.
        | A failure reaches Sentry through report() inside the command and the
        | scheduled-task failure listener. The 10-minute mutex (rather than the
        | 24h default) is for the same SIGKILL reason documented on the queue
        | worker above.
        |--------------------------------------------------------------------------
        */

        $schedule->command('amfi:sync')
            ->dailyAt('06:30')
            ->withoutOverlapping(10);

    })

    ->withExceptions(function (Exceptions $exceptions): void {
        // Before anything is logged or sent to Sentry: a database error's
        // message holds the values of the statement that failed.
        $exceptions->map(fn (\Throwable $e) => ExceptionScrubber::scrub($e));

        Integration::handles($exceptions);

        // A job reports its own failure and then rethrows so the queue records
        // and retries it; the queue worker reports what it catches too. This
        // keeps that to one report per exception.
        $exceptions->dontReportDuplicates();
    })

    ->create();
