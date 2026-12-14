<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Sentry\Event;
use Tests\Support\CapturesLogsAndSentry;
use Tests\TestCase;

/**
 * Login, set-password and verify-email links are credentials. Neither the log
 * nor Sentry may hold one, whatever fails while it is being used.
 */
class UrlTokenPrivacyTest extends TestCase
{
    use CapturesLogsAndSentry, RefreshDatabase;

    private const TOKEN = 'Raw7okenNobodyMaySee';

    protected function setUp(): void
    {
        parent::setUp();
        $this->captureLogsAndSentry();
    }

    protected function tearDown(): void
    {
        $this->deleteCapturedLog();
        parent::tearDown();
    }

    private function assertNoToken(string $expected): void
    {
        $this->assertStringContainsString($expected, $this->loggedText());
        $this->assertStringContainsString($expected, $this->sentEvents());

        foreach ([self::TOKEN, 'someone@example.test', 'someone%40example.test'] as $secret) {
            $this->assertStringNotContainsString($secret, $this->loggedText(), 'in the log file');
            $this->assertStringNotContainsString($secret, $this->sentEvents(), 'sent to Sentry');
        }
    }

    public function test_an_error_while_a_login_link_is_used(): void
    {
        User::factory()->create(['login_token' => hash('sha256', self::TOKEN), 'login_token_expires_at' => now()->addMinutes(15)]);
        User::retrieved(fn () => throw new \RuntimeException('login failed'));

        $this->get('/auto-login/'.self::TOKEN)->assertServerError();

        $this->assertNoToken('login failed');
        $this->assertStringEndsWith('/auto-login/[token]', $this->events[0]->getRequest()['url']);
    }

    public function test_an_error_on_the_set_password_page(): void
    {
        View::composer('auth.reset-password', fn () => throw new \RuntimeException('page failed'));

        $this->get('/reset-password/'.self::TOKEN.'?email=someone%40example.test')->assertServerError();

        $this->assertNoToken('page failed');
        $this->assertStringEndsWith('/reset-password/[token]', $this->events[0]->getRequest()['url']);
    }

    /** A route added later with a token in its path must be covered as well. */
    public function test_every_route_that_takes_a_token_is_covered(): void
    {
        $uris = collect(Route::getRoutes()->getRoutes())
            ->map(fn (RouteDefinition $route) => $route->uri())
            ->filter(fn (string $uri) => preg_match('/\{(token|hash|signature|code|key)\??\}/', $uri) === 1)
            ->unique()->values();

        $this->assertEqualsCanonicalizing(['auto-login/{token}', 'reset-password/{token}', 'verify-email/{id}/{hash}'], $uris->all());

        foreach ($uris as $uri) {
            $url = 'https://risksignal.test/'.preg_replace(['/\{id\}/', '/\{\w+\}/'], ['7', self::TOKEN], $uri);

            report(new \RuntimeException("could not open {$url}?signature=".self::TOKEN.'&email=someone%40example.test today'));
        }

        $this->assertNoToken('could not open');
        $this->assertStringContainsString('/verify-email/7/[token]?signature=[token]&email=[email] today', $this->loggedText());
    }

    public function test_a_url_in_any_log_line(): void
    {
        $url = 'https://risksignal.test/auto-login/'.self::TOKEN;

        Log::warning("slow page {$url}", ['url' => $url, 'nested' => ['previous' => "{$url}?token=".self::TOKEN], 'count' => 3]);
        \Sentry\captureMessage("slow page {$url}");

        $this->assertNoToken('slow page');
        $this->assertStringContainsString('"count":3', $this->loggedText());
    }

    /** Off unless SENTRY_TRACES_SAMPLE_RATE is set, but then every page is sent. */
    public function test_the_performance_trace_of_a_page(): void
    {
        $event = Event::createTransaction();
        $event->setTransaction('/auto-login/'.self::TOKEN);
        $event->setContext('trace', ['data' => ['url' => '/auto-login/'.self::TOKEN]]);
        $span = new \Sentry\Tracing\Span;
        $span->setDescription('GET /auto-login/'.self::TOKEN);
        $span->setData(['url' => '/auto-login/'.self::TOKEN]);
        $event->setSpans([$span]);

        $sent = (config('sentry.before_send_transaction'))($event);

        $this->assertSame('/auto-login/[token]', $sent->getTransaction());
        $this->assertStringNotContainsString(self::TOKEN, json_encode([$sent->getContexts(), $span->getDescription(), $span->getData()]));
    }
}
