<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\SentrySdk;

/**
 * Runs the app with Sentry switched on, as production does, and collects the
 * log file and everything Sentry would have been sent. Nothing leaves.
 */
trait CapturesLogsAndSentry
{
    /** @var list<Event> */
    private array $events = [];

    /** @var list<Breadcrumb> */
    private array $breadcrumbs = [];

    private string $logFile;

    /**
     * Sentry listens for log lines only if a DSN is set when the app boots.
     * Nothing is sent: the address is unreachable, and setUp() drops every
     * event after recording it.
     */
    public function createApplication()
    {
        $app = require Application::inferBasePath().'/bootstrap/app.php';
        $app->afterBootstrapping(LoadConfiguration::class, fn () => $app->make('config')->set('sentry.dsn', 'http://public@127.0.0.1:1/1'));
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    /** Call from setUp(), after parent::setUp(). */
    private function captureLogsAndSentry(): void
    {
        $options = SentrySdk::getCurrentHub()->getClient()->getOptions();
        $configured = $options->getBeforeSendCallback();
        $options->setBeforeSendCallback(function (Event $event, $hint) use ($configured): ?Event {
            $this->events[] = $configured($event, $hint);

            return null;
        });
        $options->setBeforeBreadcrumbCallback(function (Breadcrumb $breadcrumb): Breadcrumb {
            return $this->breadcrumbs[] = $breadcrumb;
        });

        $this->logFile = sys_get_temp_dir().'/log-privacy-'.Str::uuid().'.log';
        config([
            'logging.default' => 'single',
            'logging.channels.single.path' => $this->logFile,
            'logging.channels.single.level' => 'debug',
        ]);
        Log::forgetChannel('single');
    }

    private function deleteCapturedLog(): void
    {
        File::delete($this->logFile);
    }

    private function loggedText(): string
    {
        return File::exists($this->logFile) ? File::get($this->logFile) : '';
    }

    /** The events as they would leave, after before_send, each with its breadcrumbs. */
    private function sentEvents(): string
    {
        return json_encode(array_map(fn (Event $e) => [
            $e->getMessage(), $e->getTransaction(), $e->getRequest(), $e->getExtra(), $e->getTags(), $e->getContexts(),
            array_map(fn ($x) => $x->getValue(), $e->getExceptions()),
            array_map(fn (Breadcrumb $b) => [$b->getMessage(), $b->getMetadata()], $e->getBreadcrumbs()),
        ], $this->events), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    /** Every breadcrumb recorded, whether or not an event was sent with it, and the events. */
    private function sentryText(): string
    {
        return json_encode([
            array_map(fn (Breadcrumb $b) => [$b->getMessage(), $b->getMetadata()], $this->breadcrumbs),
            array_map(fn (Event $e) => [
                $e->getMessage(), $e->getRequest(), $e->getExtra(), $e->getTags(), $e->getContexts(),
                $e->getUser()?->getEmail(), $e->getUser()?->getUsername(),
                array_map(fn ($x) => $x->getValue(), $e->getExceptions()),
            ], $this->events),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }
}
