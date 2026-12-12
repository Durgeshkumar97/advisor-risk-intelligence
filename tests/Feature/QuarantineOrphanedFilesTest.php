<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Support\OrphanedFile;
use App\Support\Quarantine;
use App\Support\StoredFileIndex;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesUserFiles;
use Tests\TestCase;

/**
 * storage:quarantine-orphans moves files with no row aside instead of deleting
 * them, and deletes a batch only after 7 days.
 */
class QuarantineOrphanedFilesTest extends TestCase
{
    use MakesUserFiles, RefreshDatabase;

    private const ORPHANS = [
        'portfolios:2026/06/loose.csv',
        'portfolios:reports/2026/06/loose.pdf',
        'portfolios:reports/2026/06/loose-bundle.zip',
        'local:private_uploads/1700000000_Invented Client.pdf',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeStorage();
        $this->travelTo('2026-12-12 14:00:00');

        // A live user with every file type, and a row that is written oddly.
        $user = $this->userWithEveryFileType('live@example.test');
        $this->fileRow($user, ['path' => '2026//06/odd.csv']);
        Storage::disk('portfolios')->put('2026/06/odd.csv', 'x');
        foreach ($this->storedFiles() as $file) {
            $this->age($file);
        }
    }

    private function age(string $file): void
    {
        [$disk, $path] = explode(':', $file, 2);
        touch(Storage::disk($disk)->path($path), time() - 7200);
    }

    private function addOrphans(): void
    {
        foreach (self::ORPHANS as $file) {
            [$disk, $path] = explode(':', $file, 2);
            Storage::disk($disk)->put($path, "content of {$path}");
            $this->age($file);
        }
    }

    private function quarantine(int $exitCode, array $options = []): string
    {
        $actual = Artisan::call('storage:quarantine-orphans', $options);
        $output = Artisan::output(); // reading it empties it

        $this->assertNotSame('', $output);
        $this->assertSame($exitCode, $actual, $output);

        return $output;
    }

    /** @return list<string> */
    private function quarantined(): array
    {
        return Storage::disk('quarantine')->allFiles();
    }

    public function test_it_moves_orphans_with_their_folders_and_leaves_every_file_that_has_a_row(): void
    {
        $owned = $this->storedFiles();
        $this->addOrphans();

        $output = $this->quarantine(0, ['--apply' => true, '--expect' => '4']);

        $this->assertStringContainsString('Moved: 4.', $output);
        $this->assertSame($owned, $this->storedFiles());
        $this->assertEqualsCanonicalizing(
            array_map(fn (string $file) => '2026-12-12_140000/'.str_replace(':', '/', $file), self::ORPHANS),
            $this->quarantined(),
        );
        $this->assertSame('content of 2026/06/loose.csv', Storage::disk('quarantine')->get('2026-12-12_140000/portfolios/2026/06/loose.csv'));
    }

    public function test_without_apply_it_counts_and_moves_nothing(): void
    {
        $this->addOrphans();
        $before = $this->storedFiles();

        $output = $this->quarantine(0, ['--expect' => '4']);

        foreach (['[DRY RUN]', 'uploads (incl. ZIP-extracted): 1 (', 'reports: 1 (', 'bundles: 1 (', 'signup_documents: 1 (', 'TOTAL: 4 ('] as $line) {
            $this->assertStringContainsString($line, $output);
        }
        $this->assertSame($before, $this->storedFiles());
        $this->assertSame([], $this->quarantined());
    }

    public function test_apply_refuses_without_the_exact_expected_count(): void
    {
        $this->addOrphans();
        $before = $this->storedFiles();

        foreach ([[], ['--expect' => '3'], ['--expect' => '5'], ['--expect' => 'four']] as $options) {
            $this->assertStringContainsString('Nothing was moved', $this->quarantine(1, ['--apply' => true] + $options));
        }

        // An empty database: every file looks like an orphan, 13 rather than 4.
        DB::table('portfolio_files')->delete();
        DB::table('client_intakes')->delete();
        $this->assertStringContainsString('Nothing was moved', $this->quarantine(1, ['--apply' => true, '--expect' => '4']));

        $this->assertSame($before, $this->storedFiles());
        $this->assertSame([], $this->quarantined());
    }

    public function test_apply_refuses_while_a_path_still_carries_the_june_prefix(): void
    {
        $this->addOrphans();
        $this->fileRow(User::firstOrFail(), ['path' => 'portfolios/2026/06/loose.csv']);
        $before = $this->storedFiles();

        $output = $this->quarantine(1, ['--apply' => true, '--expect' => '3']);

        $this->assertStringContainsString('Run storage:repair-paths first', $output);
        $this->assertSame($before, $this->storedFiles());
    }

    public function test_recent_files_and_files_of_unknown_kind_are_counted_but_not_moved(): void
    {
        Storage::disk('portfolios')->put('2026/12/just-written.csv', 'x');
        Storage::disk('portfolios')->put('unexpected.txt', 'x');
        $this->age('portfolios:unexpected.txt');
        $this->addOrphans();

        $output = $this->quarantine(0, ['--apply' => true, '--expect' => '4']);

        $this->assertStringContainsString('Left where they are: 1 under 1 hour old, 1 of type "other"', $output);
        Storage::disk('portfolios')->assertExists(['2026/12/just-written.csv', 'unexpected.txt']);
        $this->assertCount(4, $this->quarantined());
    }

    public function test_a_file_that_gets_a_row_after_the_list_was_made_is_not_moved(): void
    {
        $this->addOrphans();
        $this->app->instance(StoredFileIndex::class, new class(fn () => $this->fileRow(User::firstOrFail(), ['path' => '2026/06/loose.csv'])) extends StoredFileIndex
        {
            public function __construct(private \Closure $afterListing) {}

            public function orphans(array $onDisk, array $rowFiles): array
            {
                return tap(parent::orphans($onDisk, $rowFiles), fn () => ($this->afterListing)());
            }
        });

        $output = $this->quarantine(0, ['--apply' => true, '--expect' => '4']);

        $this->assertStringContainsString('Moved: 3. Left because a row now points to them: 1.', $output);
        Storage::disk('portfolios')->assertExists('2026/06/loose.csv');
    }

    public function test_a_file_that_cannot_be_moved_stays_and_the_command_fails(): void
    {
        $this->addOrphans();
        $this->app->instance(Quarantine::class, new class extends Quarantine
        {
            public function take(OrphanedFile $file, string $batch): bool
            {
                return $file->type !== 'reports' && parent::take($file, $batch);
            }
        });

        $output = $this->quarantine(1, ['--apply' => true, '--expect' => '4']);

        $this->assertStringContainsString('Moved: 3.', $output);
        $this->assertStringContainsString('Could not be moved: 1.', $output);
        Storage::disk('portfolios')->assertExists('reports/2026/06/loose.pdf');
    }

    public function test_only_batches_older_than_seven_days_are_deleted_and_nothing_else(): void
    {
        $this->addOrphans();
        $stored = $this->storedFiles();
        $quarantine = Storage::disk('quarantine');
        $quarantine->put('2026-12-05_135959/portfolios/2026/06/old.csv', 'x');
        $quarantine->put('2026-12-05_140001/portfolios/2026/06/kept.csv', 'x');
        $quarantine->put('notes/2026/06/not-a-batch.txt', 'x');
        // The file's own date says nothing about when it was quarantined.
        touch($quarantine->path('2026-12-05_140001/portfolios/2026/06/kept.csv'), strtotime('2026-06-01'));

        $this->assertStringContainsString('1 batch(es), 1 file(s)', $this->quarantine(0, ['--delete-expired' => true]));
        $this->assertCount(3, $this->quarantined());

        $this->quarantine(0, ['--delete-expired' => true, '--apply' => true]);

        $this->assertSame(['2026-12-05_140001/portfolios/2026/06/kept.csv', 'notes/2026/06/not-a-batch.txt'], $this->quarantined());
        $this->assertFalse($quarantine->directoryExists('2026-12-05_135959'));
        $this->assertSame($stored, $this->storedFiles(), 'Expiry must not touch a file outside quarantine.');
    }

    public function test_a_batch_that_cannot_be_deleted_fails_so_that_the_scheduler_reports_it(): void
    {
        Storage::disk('quarantine')->put('2026-12-01_120000/portfolios/2026/06/old.csv', 'x');
        $this->app->instance(Quarantine::class, new class extends Quarantine
        {
            public function delete(string $batch): bool
            {
                return false;
            }
        });

        $this->assertStringContainsString('could not be deleted', $this->quarantine(1, ['--delete-expired' => true, '--apply' => true]));
    }

    public function test_expiry_does_not_accept_the_option_for_moving(): void
    {
        Storage::disk('quarantine')->put('2026-12-01_120000/portfolios/2026/06/old.csv', 'x');

        $this->quarantine(1, ['--delete-expired' => true, '--apply' => true, '--expect' => '4']);

        $this->assertCount(1, $this->quarantined());
    }

    public function test_it_never_prints_a_filename_or_a_path(): void
    {
        $this->addOrphans();
        Storage::disk('quarantine')->put('2026-12-01_120000/portfolios/2026/06/Another Invented Client.csv', 'x');

        $output = $this->quarantine(0)
            .$this->quarantine(1, ['--apply' => true])
            .$this->quarantine(0, ['--delete-expired' => true])
            .$this->quarantine(0, ['--delete-expired' => true, '--apply' => true])
            .$this->quarantine(0, ['--apply' => true, '--expect' => '4']);

        $this->assertStringContainsString('Deleted.', $output);
        $this->assertStringContainsString('Moved: 4.', $output);
        foreach (['Invented', 'loose', '.csv', '.pdf', 'private_uploads', '2026/', Storage::disk('quarantine')->path('')] as $text) {
            $this->assertStringNotContainsString($text, $output);
        }
    }

    public function test_the_quarantine_folder_is_private(): void
    {
        $this->addOrphans();
        $this->quarantine(0, ['--apply' => true, '--expect' => '4']);

        $this->assertSame(0700, fileperms(Storage::disk('quarantine')->path('2026-12-12_140000')) & 0777);

        $root = config('filesystems.disks.quarantine.root');
        $this->assertSame(storage_path('app/quarantine'), $root);
        $this->assertFalse(config('filesystems.disks.quarantine.serve'));
        $this->assertArrayNotHasKey('url', config('filesystems.disks.quarantine'));
        foreach (config('filesystems.links') as $target) {
            $this->assertStringStartsNotWith($target, $root);
        }
    }

    public function test_an_unexpected_error_is_reported_without_its_text(): void
    {
        $this->mock(StoredFileIndex::class)->shouldReceive('filesOnDisk')->andThrow(new \RuntimeException('Unable to list /srv/Invented Client'));

        $output = $this->quarantine(1);

        $this->assertStringContainsString('Stopped early (RuntimeException)', $output);
        $this->assertStringNotContainsString('Invented Client', $output);
    }
}
