<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Support\PortfolioTempFiles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\MakesUserFiles;
use Tests\TestCase;

/** storage:orphans counts; it never deletes and never prints a filename. */
class AuditOrphanedFilesTest extends TestCase
{
    use MakesUserFiles, RefreshDatabase;

    private string $temp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeStorage();

        // The real temp directory may hold leftovers from other programs or tests.
        $this->temp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'orphans_test_'.uniqid('', true);
        mkdir($this->temp);
        $this->app->instance(PortfolioTempFiles::class, new PortfolioTempFiles($this->temp));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->temp);
        parent::tearDown();
    }

    private function putAged(string $disk, string $path, int $bytes, int $ageSeconds = 7200): void
    {
        Storage::disk($disk)->put($path, str_repeat('x', $bytes));
        touch(Storage::disk($disk)->path($path), time() - $ageSeconds);
    }

    private function audit(array $options = []): string
    {
        $this->assertSame(0, Artisan::call('storage:orphans', $options));

        return Artisan::output();
    }

    /** One orphan of every type, with sizes that tell them apart. */
    private function makeOrphans(): void
    {
        $this->putAged('portfolios', '2026/01/loose.csv', 1024);
        $this->putAged('portfolios', 'reports/2026/01/loose.pdf', 2048);
        $this->putAged('portfolios', 'reports/2026/01/second.pdf', 2048);
        $this->putAged('portfolios', 'reports/2026/01/loose-bundle.zip', 3072);
        $this->putAged('portfolios', 'unexpected.txt', 512);
        $this->putAged('local', 'private_uploads/1700000000_Invented Client Holdings.pdf', 5120);
        $this->putAged('local', 'private_uploads/just-written.pdf', 1024, ageSeconds: 10);

        mkdir($this->temp.'/portfolio_zip_x');
        file_put_contents($this->temp.'/portfolio_zip_x/entry_0.csv', str_repeat('x', 1024));
        touch($this->temp.'/portfolio_zip_x', time() - 7200);
        file_put_contents($bundle = $this->temp.'/'.Str::uuid().'-bundle.zip', str_repeat('x', 4096));
        touch($bundle, time() - 7200);
    }

    public function test_it_counts_unreferenced_files_by_type_and_leaves_out_files_that_have_a_row(): void
    {
        $this->userWithEveryFileType('live@example.test');
        $this->softDelete($this->userWithEveryFileType('deleted@example.test'), 10);
        foreach ($this->storedFiles() as $file) {
            [$disk, $path] = explode(':', $file, 2);
            touch(Storage::disk($disk)->path($path), time() - 7200);
        }
        $this->makeOrphans();

        $output = $this->audit();

        foreach ([
            'uploads (incl. ZIP-extracted): 1 (1.0 KB)',
            'reports: 2 (4.0 KB)',
            'bundles: 1 (3.0 KB)',
            'signup_documents: 1 (5.0 KB)',
            'other: 1 (512.0 B)',
            'temp extraction folders: 1 (1.0 KB)',
            'temp bundle ZIPs: 1 (4.0 KB)',
            'TOTAL: 8 (18.5 KB)',
            'Not counted above: 1 unreferenced file(s) under 1 hour old (1.0 KB)',
        ] as $line) {
            $this->assertStringContainsString($line, $output);
        }
    }

    public function test_it_deletes_nothing_with_or_without_the_dry_run_flag(): void
    {
        $this->userWithEveryFileType('live@example.test');
        $this->makeOrphans();
        $before = [$this->storedFiles(), File::allFiles($this->temp)];

        $this->audit();
        $this->audit(['--dry-run' => true]);

        $this->assertEquals($before, [$this->storedFiles(), File::allFiles($this->temp)]);
        $this->assertDatabaseCount('portfolio_files', 3);
        $this->assertDatabaseCount('client_intakes', 1);
    }

    public function test_it_never_prints_a_filename_or_a_path(): void
    {
        $this->makeOrphans();
        $this->signupRow('gone@example.test', 'private_uploads/1700000001_Another Invented Client.pdf');

        $output = $this->audit();

        foreach (['Invented', 'loose', 'second', 'unexpected', '.pdf', '.csv', 'private_uploads', '2026/', $this->temp, Storage::disk('local')->path('')] as $text) {
            $this->assertStringNotContainsString($text, $output);
        }
    }

    public function test_an_unreadable_disk_fails_without_figures_or_the_path_in_the_exception(): void
    {
        Storage::shouldReceive('disk')->andThrow(new \RuntimeException('Unable to list /srv/Invented Client'));

        $this->assertSame(1, Artisan::call('storage:orphans'));
        $output = Artisan::output();

        $this->assertStringContainsString('Could not read the stored files', $output);
        $this->assertStringNotContainsString('Invented Client', $output);
        $this->assertStringNotContainsString('TOTAL', $output);
    }

    public function test_rows_whose_file_is_missing_have_their_own_section_that_shows_the_june_prefix(): void
    {
        $user = User::factory()->create();
        // Changed by the June migration: the file is there, the row points elsewhere.
        $this->fileRow($user, ['path' => 'portfolios/2026/06/a.csv', 'report_path' => 'portfolios/reports/2026/06/a.pdf']);
        $this->putAged('portfolios', '2026/06/a.csv', 1024);
        $this->putAged('portfolios', 'reports/2026/06/a.pdf', 1024);
        // Really gone, and really there.
        $this->fileRow($user, ['path' => '2026/07/gone.csv']);
        $this->fileRow($user, ['path' => '2026/07/here.csv']);
        $this->putAged('portfolios', '2026/07/here.csv', 1024);

        $output = $this->audit();

        $section = strstr($output, 'ROWS WHOSE FILE IS MISSING');
        $this->assertNotFalse($section);
        $this->assertStringContainsString('uploads: 2 missing of 3 (1 found in an older place, 1 not found at all)', $section);
        $this->assertStringContainsString('reports: 1 missing of 1 (1 found in an older place, 0 not found at all)', $section);
        $this->assertStringContainsString('prefix: 2', $section);
        // A file only its old path leads to still has a row: not an orphan.
        $this->assertStringContainsString('TOTAL: 0 (0.0 B)', $output);
    }
}
