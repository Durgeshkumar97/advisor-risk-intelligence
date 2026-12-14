<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class DailyScheduleTest extends TestCase
{
    /** @return Collection<int, Event> */
    private function scheduled(string $command): Collection
    {
        app(Kernel::class)->all();

        return collect(app(Schedule::class)->events())
            ->filter(fn (Event $event) => str_contains((string) $event->command, $command))
            ->values();
    }

    public function test_failed_jobs_older_than_a_week_are_pruned_daily(): void
    {
        $events = $this->scheduled('queue:prune-failed');

        $this->assertCount(1, $events);
        $this->assertStringEndsWith('queue:prune-failed --hours=168', $events[0]->command);
        $this->assertSame('45 2 * * *', $events[0]->expression);
        // Foreground, so the framework reports a non-zero exit.
        $this->assertFalse($events[0]->runInBackground);
    }

    public function test_the_market_risk_sync_is_not_scheduled_but_can_still_be_run_by_hand(): void
    {
        $this->assertCount(0, $this->scheduled('market-risk'));
        $this->assertArrayHasKey('market-risk:sync', Artisan::all());
        // The schedule itself loaded.
        $this->assertCount(1, $this->scheduled('risk:generate'));
    }
}
