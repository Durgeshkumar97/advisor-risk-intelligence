<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Tests\TestCase;

/** Only the deletion of expired batches runs by itself; moving files never does. */
class QuarantineExpiryScheduleTest extends TestCase
{
    public function test_expired_batches_are_deleted_daily_and_nothing_is_moved_by_the_schedule(): void
    {
        app(Kernel::class)->all();

        $events = collect(app(Schedule::class)->events())
            ->filter(fn (Event $event) => str_contains((string) $event->command, 'storage:quarantine-orphans'));

        $this->assertCount(1, $events);
        $event = $events->first();
        $this->assertStringEndsWith('storage:quarantine-orphans --delete-expired --apply', $event->command);
        $this->assertSame('30 2 * * *', $event->expression);
        $this->assertSame(10, $event->expiresAt);
        // Foreground, so the framework reports a non-zero exit.
        $this->assertFalse($event->runInBackground);
    }
}
