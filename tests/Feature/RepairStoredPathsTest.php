<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Portfolio;
use App\Models\PortfolioFile;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesUserFiles;
use Tests\TestCase;

require_once __DIR__.'/../Support/SharedFixtures.php';

/** storage:repair-paths points rows the June migration changed back at their files. */
class RepairStoredPathsTest extends TestCase
{
    use MakesUserFiles, RefreshDatabase;

    private string $storage;

    private User $user;

    private PortfolioFile $zip;

    private PortfolioFile $client;

    protected function setUp(): void
    {
        parent::setUp();

        // The command keeps its record under storage/logs.
        $this->storage = sys_get_temp_dir().DIRECTORY_SEPARATOR.'repair_test_'.uniqid('', true);
        mkdir($this->storage.'/logs', recursive: true);
        $this->app->useStoragePath($this->storage);

        $this->fakeStorage();
        $this->user = activeSubscriberUser();

        foreach (['2026/06/a.zip', 'reports/2026/06/a-bundle.zip', '2026/06/b.csv', 'reports/2026/06/b.pdf'] as $path) {
            Storage::disk('portfolios')->put($path, $path);
        }
        $this->zip = $this->fileRow($this->user, [
            'path' => 'portfolios/2026/06/a.zip', 'bundle_report_path' => 'portfolios/reports/2026/06/a-bundle.zip', 'status' => 'processed',
        ]);
        $this->client = $this->fileRow($this->user, [
            'portfolio_id' => Portfolio::create(['user_id' => $this->user->id, 'name' => 'Client'])->id,
            'path' => 'portfolios/2026/06/b.csv', 'report_path' => 'portfolios/reports/2026/06/b.pdf', 'status' => 'processed',
            'meta' => ['extracted_from_zip_id' => $this->zip->id],
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    private function repair(array $options = []): string
    {
        $this->assertSame(0, Artisan::call('storage:repair-paths', $options));

        return Artisan::output();
    }

    /** @return list<array<string, mixed>> */
    private function rows(): array
    {
        return DB::table('portfolio_files')->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all();
    }

    public function test_all_four_download_routes_work_again_after_the_repair(): void
    {
        $routes = [
            [route('file.view', $this->zip->id), '2026/06/a.zip'],
            [route('file.bundle.download', $this->zip->id), 'reports/2026/06/a-bundle.zip'],
            [route('file.view', $this->client->id), '2026/06/b.csv'],
            [route('report.view', $this->client->id), 'reports/2026/06/b.pdf'],
            [route('report.download', $this->client->id), 'reports/2026/06/b.pdf'],
        ];
        foreach ($routes as [$url]) {
            $this->actingAs($this->user)->get($url)->assertNotFound();
        }
        $files = $this->storedFiles();

        $this->repair(['--apply' => true]);

        foreach ($routes as [$url, $content]) {
            $this->assertSame($content, $this->actingAs($this->user)->get($url)->assertOk()->streamedContent());
        }
        $this->assertSame($files, $this->storedFiles());
    }

    public function test_without_apply_it_counts_by_type_and_changes_nothing(): void
    {
        $before = $this->rows();

        $output = $this->repair();

        foreach (['[DRY RUN]', 'uploads: 1 to repair', 'zip_extracted: 1 to repair', 'reports: 1 to repair', 'bundles: 1 to repair', 'TOTAL: 4 to repair'] as $line) {
            $this->assertStringContainsString($line, $output);
        }
        $this->assertSame($before, $this->rows());
    }

    public function test_it_changes_only_prefixed_paths_whose_file_is_in_the_older_place(): void
    {
        $disk = Storage::disk('portfolios');
        $disk->put('portfolios/2026/06/both.csv', 'x');
        $disk->put('2026/06/both.csv', 'x');
        $disk->put('2026/07/normal.csv', 'x');
        $this->fileRow($this->user, ['path' => 'portfolios/2026/06/both.csv']);
        $this->fileRow($this->user, ['path' => 'portfolios/2026/06/gone.csv']);
        $this->fileRow($this->user, ['path' => '2026/07/normal.csv']);
        $this->fileRow($this->user, ['path' => '2026/07/gone.csv']);
        $before = $this->rows();

        $output = $this->repair(['--apply' => true]);

        $this->assertStringContainsString('Left alone: 1 with a file at the stored path, 1 whose file was not found', $output);
        $this->assertStringContainsString("Rows' paths changed: 4", $output);
        $before[0]['path'] = '2026/06/a.zip';
        $before[0]['bundle_report_path'] = 'reports/2026/06/a-bundle.zip';
        $before[1]['path'] = '2026/06/b.csv';
        $before[1]['report_path'] = 'reports/2026/06/b.pdf';
        $this->assertSame($before, $this->rows());

        // Running it again finds nothing more to do.
        $this->assertStringContainsString('TOTAL: 0 to repair', $this->repair(['--apply' => true]));
        $this->assertSame($before, $this->rows());
    }

    public function test_it_prints_no_path_and_records_the_row_ids_whatever_the_log_level(): void
    {
        config(['logging.channels.single.level' => 'error']);

        $output = $this->repair();
        $this->assertFileDoesNotExist($this->storage.'/logs/path-repair.log');
        $output .= $this->repair(['--apply' => true]);
        $record = file_get_contents($this->storage.'/logs/path-repair.log');

        $this->assertStringContainsString(json_encode(['row_ids_by_column' => [
            'path' => [$this->zip->id, $this->client->id], 'bundle_report_path' => [$this->zip->id], 'report_path' => [$this->client->id],
        ]]), $record);
        foreach (['2026/', '.zip', '.csv', '.pdf', 'holdings'] as $text) {
            $this->assertStringNotContainsString($text, $output.$record);
        }
    }

    public function test_nothing_is_changed_when_the_record_cannot_be_written(): void
    {
        $before = $this->rows();
        mkdir($this->storage.'/logs/path-repair.log'); // a folder where the file should go

        $this->assertSame(1, Artisan::call('storage:repair-paths', ['--apply' => true]));

        $this->assertSame($before, $this->rows());
    }

    public function test_a_failure_changes_no_row_and_prints_no_path(): void
    {
        $before = $this->rows();
        // Fails after the second change has been written.
        $updates = 0;
        DB::listen(function (QueryExecuted $query) use (&$updates): void {
            if (str_starts_with($query->sql, 'update') && ++$updates === 2) {
                throw new \RuntimeException('failed on portfolios/2026/06/b.csv');
            }
        });

        $this->assertSame(1, Artisan::call('storage:repair-paths', ['--apply' => true]));

        $this->assertStringContainsString('No row was changed', $output = Artisan::output());
        $this->assertStringNotContainsString('2026/', $output);
        $this->assertSame($before, $this->rows());
    }
}
