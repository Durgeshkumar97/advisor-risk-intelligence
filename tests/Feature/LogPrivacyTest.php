<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Portfolio;
use App\Models\PortfolioAsset;
use App\Models\PortfolioFile;
use App\Models\User;
use App\Services\StockRiskService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\SentrySdk;
use Tests\Support\BrokerExportFixtures;
use Tests\TestCase;

require_once __DIR__.'/../Support/SharedFixtures.php';

/**
 * Nothing that identifies a client reaches the log file or Sentry: not the
 * uploaded file's name, the client's name, a holding, or an email address.
 *
 * Runs the app with Sentry switched on, as production does, and collects what
 * would have been sent. The log file is read back from disk at debug level.
 * Every name here is invented.
 */
class LogPrivacyTest extends TestCase
{
    use RefreshDatabase;

    /** Any of these in the output is a leak. Compared without regard to case. */
    private const PERSONAL = ['Zorvath', 'Quillon', 'Plumbago', 'advisor.privacy@example.test', 'ZZPRV1234Q'];

    private const FILENAME = 'Zorvath Quillon ZZPRV1234Q.csv';

    /** @var list<Event> */
    private array $events = [];

    /** @var list<Breadcrumb> */
    private array $breadcrumbs = [];

    private string $logFile;

    private User $user;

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

    protected function setUp(): void
    {
        parent::setUp();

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

        Mail::fake();
        Storage::fake('portfolios');

        $this->user = activeSubscriberUser();
        $this->user->update(['email' => 'advisor.privacy@example.test']);
    }

    protected function tearDown(): void
    {
        File::delete($this->logFile);
        parent::tearDown();
    }

    private function csv(string $fund = 'Plumbago Gilt Fund'): string
    {
        return "Scheme Name,ISIN,Units,Invested Value,Current Value\n{$fund},,10,1000,1100\n";
    }

    private function noStockClassifier(): void
    {
        $this->mock(StockRiskService::class)->shouldReceive('classifyBatch')->andReturn([]);
    }

    private function upload(UploadedFile $file, array $fields = []): void
    {
        // A browser always sends Content-Length; Sentry reads the form only if it is there.
        $this->actingAs($this->user)
            ->withHeaders(['Content-Length' => '900'])
            ->post(route('portfolio.upload.store'), $fields + ['file' => $file]);
    }

    private function loggedText(): string
    {
        return File::exists($this->logFile) ? File::get($this->logFile) : '';
    }

    /** Everything Sentry was given, as one string. */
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

    /** @param  string  $expected  a line that must be there, so an empty log cannot pass */
    private function assertNothingPersonal(string $expected): void
    {
        $this->assertStringContainsString($expected, $this->loggedText());
        $this->assertStringContainsString($expected, $this->sentryText());

        foreach (self::PERSONAL as $value) {
            $this->assertStringNotContainsStringIgnoringCase($value, $this->loggedText(), 'in the log file');
            $this->assertStringNotContainsStringIgnoringCase($value, $this->sentryText(), 'sent to Sentry');
        }
    }

    // ─── upload and report ───────────────────────────────────────────────

    public function test_an_upload_and_its_report_log_neither_the_filename_nor_the_client(): void
    {
        $this->noStockClassifier();

        $this->upload(UploadedFile::fake()->createWithContent(self::FILENAME, $this->csv()), ['client_name' => 'Zorvath Quillon']);
        \Sentry\captureMessage('something else went wrong in the same request');

        $file = PortfolioFile::sole();
        $this->assertTrue($file->isProcessed());
        $this->assertSame(self::FILENAME, $file->original_name);
        Storage::disk('portfolios')->assertExists($file->report_path);
        $this->assertCount(1, $this->events);
        $this->assertNothingPersonal('ProcessPortfolioFile: completed.');
        // Still enough to follow one file through the log.
        $this->assertStringContainsString('"extension":"csv"', $this->loggedText());
    }

    public function test_a_zip_logs_no_folder_or_file_name_from_inside_it(): void
    {
        $this->noStockClassifier();
        $path = sys_get_temp_dir().'/log-privacy-'.Str::uuid().'.zip';
        BrokerExportFixtures::zip($path, [
            'Zorvath Quillon/zorvath one.csv' => $this->csv(),
            // A row with no name makes a row error, which is prefixed with the filename.
            'Zorvath Quillon/zorvath two.csv' => $this->csv('Plumbago Liquid Fund').",INF000000001,5,500,600\n",
            '../zorvath escape.csv' => 'x',
        ]);

        $this->upload(new UploadedFile($path, 'Quillon family.zip', 'application/zip', null, true));
        File::delete($path);

        $this->assertNotNull(PortfolioFile::whereNull('meta->extracted_from_zip_id')->sole()->bundle_report_path);
        $this->assertNotEmpty(PortfolioFile::whereNotNull('report_path')->sole()->meta['parse_errors']);
        $this->assertNothingPersonal('rejected unsafe entry names');
    }

    public function test_a_zip_with_nothing_usable_logs_no_entry_name(): void
    {
        $this->noStockClassifier();
        $path = Storage::disk('portfolios')->path('z.zip');
        BrokerExportFixtures::zip($path, ['zorvath notes.txt' => 'x']);
        $file = PortfolioFile::create([
            'user_id' => $this->user->id, 'original_name' => 'Quillon.zip', 'stored_name' => 'z.zip', 'path' => 'z.zip',
            'mime_type' => 'application/zip', 'file_size' => 1, 'status' => PortfolioFile::STATUS_PENDING,
        ]);

        \App\Jobs\ProcessPortfolioFile::dispatchSync($file);

        $this->assertArrayHasKey('zorvath notes.txt', $file->fresh()->meta['skip_reasons']);
        $this->assertNothingPersonal('no valid files found');
    }

    // ─── exceptions ──────────────────────────────────────────────────────

    public function test_a_database_error_while_processing_names_no_client_file_or_holding(): void
    {
        $this->noStockClassifier();
        PortfolioAsset::creating(fn (PortfolioAsset $asset) => $asset->setAttribute('no_such_column', 1));

        $this->upload(UploadedFile::fake()->createWithContent(self::FILENAME, $this->csv()), ['client_name' => 'Zorvath Quillon']);

        $this->assertTrue(PortfolioFile::sole()->isFailed());
        $this->assertCount(1, $this->events);
        // What failed is still there: the SQL state, the table and the statement.
        $this->assertNothingPersonal('insert into');
        $this->assertStringContainsString('SQLSTATE', $this->loggedText());
        $this->assertStringContainsString('no_such_column', $this->loggedText());
    }

    public function test_a_reported_exception_loses_personal_values_wherever_it_carries_them(): void
    {
        $driver = new \PDOException("SQLSTATE[23000]: Duplicate entry 'Zorvath O'Quillon' for key 'portfolios.name'");
        $query = new \Illuminate\Database\QueryException('mysql', 'insert into portfolios (name) values (?)', ["Zorvath O'Quillon"], $driver);
        $wrapped = new \RuntimeException('Could not render: '.$query->getMessage().' for advisor.privacy@example.test, PAN ZZPRV1234Q', 0, $query);

        report($wrapped);

        $this->assertNothingPersonal('Could not render: SQLSTATE[23000]');
        $this->assertStringContainsString('portfolios.name', $this->loggedText());
    }

    public function test_the_failed_jobs_table_keeps_no_values_from_a_failed_job(): void
    {
        config(['queue.default' => 'database', 'queue.failed.driver' => 'database-uuids']);
        // Passed in, not written in the closure: a trace quotes the closure's source.
        $name = 'Zorvath Quillon';
        dispatch(fn () => DB::table('no_such_table')->insert(['name' => $name]));

        $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 1]);

        $exception = DB::table('failed_jobs')->sole()->exception;
        $this->assertStringContainsString('no_such_table', $exception);
        $this->assertStringNotContainsString('Zorvath', $exception);
        $this->assertNothingPersonal('no_such_table');
    }

    public function test_stack_traces_carry_no_arguments_whatever_php_ini_says(): void
    {
        $boot = "require 'vendor/autoload.php'; require 'bootstrap/app.php'; echo ini_get('zend.exception_ignore_args');";

        $output = Process::path(base_path())
            ->run([PHP_BINARY, '-d', 'zend.exception_ignore_args=0', '-r', $boot])
            ->output();

        $this->assertSame('1', $output);
    }

    // ─── Sentry's copy of the request ────────────────────────────────────

    public function test_sentry_is_not_given_form_fields_query_strings_or_the_referring_page(): void
    {
        Route::post('/log-privacy-probe', fn () => report(new \RuntimeException('probe failed')));

        $this->withHeaders(['Content-Length' => '50', 'Referer' => 'https://risksignal.test/reset?email=advisor.privacy@example.test'])
            ->post('/log-privacy-probe?email=advisor.privacy%40example.test&name=Zorvath', ['client_name' => 'Quillon']);

        $request = $this->events[0]->getRequest();
        $this->assertStringEndsWith('/log-privacy-probe', $request['url']);
        $this->assertSame('POST', $request['method']);
        $this->assertNothingPersonal('probe failed');
    }

    public function test_a_failed_login_does_not_send_the_email_to_sentry(): void
    {
        $this->post(route('login'), ['email' => 'advisor.privacy@example.test', 'password' => 'wrong']);
        Log::warning('after the login attempt');

        $this->assertNothingPersonal('after the login attempt');
    }

    // ─── holdings and advisors ───────────────────────────────────────────

    public function test_the_stock_classifier_logs_how_many_symbols_not_which(): void
    {
        config(['services.risk_service.url' => '']);
        (new StockRiskService)->classifyBatch(['PLUMBAGO', 'ZORVATH']);

        config(['services.risk_service.url' => 'http://risk-service.test']);
        Http::fakeSequence()
            ->push('', 500)
            ->push(['results' => [['symbol' => 'PLUMBAGO', 'risk_level' => null, 'error' => 'no data for PLUMBAGO']]])
            ->whenEmpty(fn () => throw new \RuntimeException('unreachable'));
        foreach (range(1, 3) as $ignored) {
            (new StockRiskService)->classifyBatch(['PLUMBAGO', 'ZORVATH']);
        }

        $this->assertNothingPersonal('RISK_SERVICE_URL is not configured');
        foreach (['returned an error response', 'classification failed upstream', 'unreachable'] as $line) {
            $this->assertStringContainsString($line, $this->loggedText());
        }
        $this->assertStringContainsString('"symbol_count":2', $this->loggedText());
    }

    public function test_the_daily_signal_logs_the_advisor_by_id_only(): void
    {
        $this->artisan('risk:generate')->assertSuccessful();

        $portfolio = Portfolio::create(['user_id' => $this->user->id, 'name' => 'Zorvath Quillon']);
        PortfolioAsset::create([
            'portfolio_id' => $portfolio->id, 'name' => 'Plumbago Industries', 'asset_type' => 'stock', 'symbol' => 'PLUMBAGO',
            'quantity' => 1, 'buy_price' => 100, 'current_price' => 110, 'invested_value' => 100, 'current_value' => 110,
            'profit_loss' => 10, 'risk_score' => 50, 'risk_level' => 'MEDIUM',
        ]);
        $this->artisan('risk:generate')->assertSuccessful();

        Mail::shouldReceive('to')->andThrow(new \RuntimeException('550 <advisor.privacy@example.test> rejected'));
        $this->artisan('risk:generate')->assertSuccessful();

        $this->assertNothingPersonal('no holdings, nothing scored');
        $this->assertStringContainsString('signal sent', $this->loggedText());
        $this->assertStringContainsString('user failed', $this->loggedText());
        $this->assertStringContainsString('"user_id":'.$this->user->id, $this->loggedText());
    }
}
