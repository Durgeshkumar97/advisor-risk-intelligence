<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\PortfolioFile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesUserFiles;
use Tests\TestCase;

/**
 * users:purge removes every file a user's rows point to, not only the rows:
 * once the rows are gone nothing else knows where the files are.
 */
class PurgeDeletedUsersFilesTest extends TestCase
{
    use MakesUserFiles, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeStorage();
    }

    public function test_every_file_type_is_deleted_and_other_users_files_stay(): void
    {
        $this->userWithEveryFileType('live@example.test');
        $recent = $this->userWithEveryFileType('recent@example.test');
        $this->softDelete($recent, 29);
        $others = $this->storedFiles();
        $this->assertCount(14, $others);

        $purged = $this->userWithEveryFileType('purged@example.test');
        $this->softDelete($purged, 31);
        $this->assertCount(21, $this->storedFiles());

        $this->artisan('users:purge')->assertSuccessful();

        $this->assertSame($others, $this->storedFiles());
        $this->assertNull(User::withTrashed()->find($purged->id));
        $this->assertSame(0, PortfolioFile::where('user_id', $purged->id)->count());
        $this->assertSame(6, PortfolioFile::count());
    }

    public function test_a_file_that_cannot_be_deleted_keeps_every_row_and_the_next_run_finishes(): void
    {
        $user = $this->userWithEveryFileType('purged@example.test');
        $this->softDelete($user, 31);
        $report = PortfolioFile::where('user_id', $user->id)->whereNotNull('report_path')->value('report_path');
        $this->makeUndeletable('portfolios', $report);

        $this->artisan('users:purge')
            ->expectsOutputToContain("Failed to purge user #{$user->id}: Could not delete from storage: reports=1.")
            ->assertFailed(); // so that the scheduler reports it

        $this->assertNotNull(User::withTrashed()->find($user->id));
        $this->assertSame(3, PortfolioFile::where('user_id', $user->id)->count());
        $this->assertDatabaseCount('portfolios', 2);
        $this->assertDatabaseCount('client_intakes', 1);
        // One stuck file does not keep the others on disk.
        $this->assertSame(["portfolios:{$report}/stuck"], $this->storedFiles());

        Storage::disk('portfolios')->deleteDirectory($report);
        $this->artisan('users:purge')->assertSuccessful();

        $this->assertNull(User::withTrashed()->find($user->id));
        $this->assertDatabaseCount('portfolio_files', 0);
    }

    public function test_one_stuck_user_does_not_stop_the_next_one(): void
    {
        $stuck = User::factory()->create();
        $this->fileRow($stuck, ['path' => '2026/01/stuck.csv']);
        $this->makeUndeletable('portfolios', '2026/01/stuck.csv');
        $next = User::factory()->create();
        $this->fileRow($next, ['path' => '2026/01/next.csv']);
        Storage::disk('portfolios')->put('2026/01/next.csv', 'x');
        $this->softDelete($stuck, 32);
        $this->softDelete($next, 31);

        $this->artisan('users:purge')->assertFailed();

        $this->assertNotNull(User::withTrashed()->find($stuck->id));
        $this->assertNull(User::withTrashed()->find($next->id));
        Storage::disk('portfolios')->assertMissing('2026/01/next.csv');
    }

    public function test_a_file_already_missing_does_not_block_the_rest(): void
    {
        $user = $this->userWithEveryFileType('purged@example.test');
        $this->softDelete($user, 31);
        Storage::disk('portfolios')->delete(PortfolioFile::whereNotNull('bundle_report_path')->value('bundle_report_path'));

        $this->artisan('users:purge')->assertSuccessful();

        $this->assertSame([], $this->storedFiles());
        $this->assertNull(User::withTrashed()->find($user->id));
    }

    public function test_paths_changed_by_the_june_migration_are_found_where_the_files_really_are(): void
    {
        $user = User::factory()->create();
        $this->fileRow($user, [
            'path' => 'portfolios/2026/06/a.zip',
            'report_path' => 'portfolios/reports/2026/06/a.pdf',
            'bundle_report_path' => 'portfolios/reports/2026/06/a-bundle.zip',
        ]);
        foreach (['2026/06/a.zip', 'reports/2026/06/a.pdf', 'reports/2026/06/a-bundle.zip'] as $path) {
            Storage::disk('portfolios')->put($path, 'x');
        }
        $this->softDelete($user, 31);

        $this->artisan('users:purge')->assertSuccessful();

        $this->assertSame([], $this->storedFiles());
    }

    public function test_a_signup_document_from_before_the_default_disk_moved_is_deleted(): void
    {
        $user = User::factory()->create(['email' => 'early@example.test']);
        $this->signupRow('early@example.test', 'private_uploads/early.pdf');
        Storage::disk('portfolios')->put('private_uploads/early.pdf', 'x');
        $this->softDelete($user, 31);

        $this->artisan('users:purge')->assertSuccessful();

        $this->assertSame([], $this->storedFiles());
    }

    public function test_a_dry_run_counts_each_file_type_and_deletes_nothing(): void
    {
        $user = $this->userWithEveryFileType('purged@example.test');
        $this->fileRow($user, ['path' => '2026/01/gone.csv']);
        $this->softDelete($user, 31);
        $before = $this->storedFiles();

        Artisan::call('users:purge', ['--dry-run' => true]);

        $this->assertStringContainsString(
            'files on disk: uploads=1, zip_extracted=2, reports=2, bundles=1, signup_documents=1, files_already_missing=1',
            Artisan::output(),
        );
        $this->assertSame($before, $this->storedFiles());
        $this->assertNotNull(User::withTrashed()->find($user->id));
        $this->assertDatabaseCount('portfolio_files', 4);
    }

    public function test_someone_restored_while_the_command_runs_keeps_their_files_and_rows(): void
    {
        $first = User::factory()->create();
        $this->softDelete($first, 32);
        $back = $this->userWithEveryFileType('back@example.test');
        $this->softDelete($back, 31);
        $before = $this->storedFiles();
        // Both are on the command's list; the second returns while the first is purged.
        User::forceDeleted(fn (User $user) => $user->is($first) ? User::withTrashed()->find($back->id)->restore() : null);

        $this->artisan('users:purge')->assertSuccessful();

        $this->assertNotNull(User::find($back->id));
        $this->assertSame($before, $this->storedFiles());
    }
}
