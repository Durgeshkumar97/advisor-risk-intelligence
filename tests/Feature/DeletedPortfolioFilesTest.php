<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Portfolio;
use App\Models\PortfolioFile;
use App\Models\RiskScore;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesUserFiles;
use Tests\TestCase;

require_once __DIR__.'/../Support/SharedFixtures.php';

/**
 * What portfolio delete left behind before b4a6f94: the report, the ZIP and the
 * bundle on disk, with rows whose portfolio_id had become null. Their links
 * must not open, and storage:quarantine-deleted-portfolios clears them up.
 */
class DeletedPortfolioFilesTest extends TestCase
{
    use MakesUserFiles, RefreshDatabase;

    private const COMMAND = 'storage:quarantine-deleted-portfolios';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeStorage();
        $this->user = activeSubscriberUser();
        $this->actingAs($this->user);
    }

    /** A processed upload with a report and a score. */
    private function fileWithReport(string $name): PortfolioFile
    {
        $portfolio = Portfolio::create(['user_id' => $this->user->id, 'name' => $name]);
        $file = $this->fileRow($this->user, [
            'portfolio_id' => $portfolio->id, 'path' => "2026/07/{$name}.csv", 'report_path' => "reports/2026/07/{$name}.pdf",
            'status' => PortfolioFile::STATUS_PROCESSED,
        ]);
        Storage::disk('portfolios')->put($file->path, 'x');
        Storage::disk('portfolios')->put($file->report_path, 'x');
        RiskScore::create(['user_id' => $this->user->id, 'portfolio_id' => $portfolio->id, 'score' => 40, 'generated_at' => now()]);

        return $file;
    }

    /** What PortfolioController::destroy did before b4a6f94. */
    private function deletePortfolioTheOldWay(PortfolioFile $file): void
    {
        Storage::disk('portfolios')->delete($file->path);
        Portfolio::findOrFail($file->portfolio_id)->delete();
        $this->assertNull($file->refresh()->portfolio_id);
    }

    /** @return array{PortfolioFile, PortfolioFile, PortfolioFile} the ZIP and its two clients' files */
    private function zipOfTwoClients(): array
    {
        $owner = $this->userWithEveryFileType('zip@example.test');
        PortfolioFile::where('user_id', $owner->id)->update(['user_id' => $this->user->id]);

        return [
            PortfolioFile::whereNotNull('bundle_report_path')->sole(),
            ...PortfolioFile::whereNotNull('meta->extracted_from_zip_id')->orderBy('id')->get()->all(),
        ];
    }

    /** A single file uploaded before 6 October without choosing a portfolio. */
    private function uploadThatNeverHadAPortfolio(string $path, bool $stored = true): PortfolioFile
    {
        if ($stored) {
            Storage::disk('portfolios')->put($path, str_repeat('x', 2048));
        }

        return $this->fileRow($this->user, ['path' => $path, 'status' => PortfolioFile::STATUS_FAILED, 'meta' => ['extension' => 'csv']]);
    }

    // ─── links ───────────────────────────────────────────────────────────

    public function test_the_report_of_a_deleted_portfolio_does_not_open_and_another_still_does(): void
    {
        $kept = $this->fileWithReport('kept');
        $gone = $this->fileWithReport('gone');
        $this->deletePortfolioTheOldWay($gone);

        foreach (['file.view', 'report.view', 'report.download'] as $route) {
            $this->get(route($route, $gone->id))->assertNotFound();
            $this->get(route($route, $kept->id))->assertOk();
        }
    }

    public function test_a_zip_and_bundle_holding_a_deleted_client_do_not_open(): void
    {
        [$zip, $gone, $kept] = $this->zipOfTwoClients();
        $this->get(route('file.bundle.download', $zip->id))->assertOk();

        $this->deletePortfolioTheOldWay($gone);

        $this->get(route('file.bundle.download', $zip->id))->assertNotFound();
        $this->get(route('file.view', $zip->id))->assertNotFound();
        $this->get(route('report.view', $kept->id))->assertOk();
    }

    public function test_a_zip_whose_client_went_through_the_old_single_file_delete_does_not_open(): void
    {
        [$zip, $gone] = $this->zipOfTwoClients();
        $gone->delete();

        $this->get(route('file.bundle.download', $zip->id))->assertNotFound();
        $this->get(route('file.view', $zip->id))->assertNotFound();
    }

    // ─── the command ─────────────────────────────────────────────────────

    public function test_it_moves_the_files_and_removes_the_rows_and_scores_of_deleted_portfolios_only(): void
    {
        $kept = $this->fileWithReport('kept');
        $gone = $this->fileWithReport('Zorvath');
        $this->deletePortfolioTheOldWay($gone);
        [$zip, $goneClient, $keptClient] = $this->zipOfTwoClients();
        $this->deletePortfolioTheOldWay($goneClient);
        $never = $this->uploadThatNeverHadAPortfolio('2026/05/Quillon.csv');
        // Until 28 September a user with no holdings got one of these a day.
        $empty = RiskScore::create(['user_id' => $this->user->id, 'score' => 0, 'generated_at' => now(), 'meta' => ['has_holdings' => false]]);
        $before = Storage::disk('portfolios')->allFiles();

        // A dry run changes nothing, and prints counts but no name or path.
        $this->assertSame(0, Artisan::call(self::COMMAND));
        $output = Artisan::output();
        $this->assertStringContainsString('TOTAL rows: 3', $output);
        $this->assertStringContainsString('reports: 2', $output);
        $this->assertStringContainsString('bundles: 1', $output);
        $this->assertStringContainsString('Risk scores to remove: 2', $output);
        $this->assertStringContainsString('still stored: 1 (2.0 KB)', $output);
        foreach (['Zorvath', 'Quillon', '.csv', '.pdf', '.zip', 'Client One', 'reports/'] as $name) {
            $this->assertStringNotContainsString($name, $output);
        }
        $this->assertSame($before, Storage::disk('portfolios')->allFiles());
        $this->assertDatabaseCount('portfolio_files', 6);

        $this->artisan(self::COMMAND, ['--apply' => true, '--expect' => '3'])->assertSuccessful();

        $moved = [$gone->report_path, $goneClient->report_path, $zip->path, $zip->bundle_report_path];
        $this->assertEqualsCanonicalizing(array_values(array_diff($before, $moved)), Storage::disk('portfolios')->allFiles());
        $quarantined = array_map(fn (string $path) => explode('/', $path, 3)[2], Storage::disk('quarantine')->allFiles());
        $this->assertEqualsCanonicalizing($moved, $quarantined);
        $this->assertEqualsCanonicalizing([$kept->id, $keptClient->id, $never->id], PortfolioFile::pluck('id')->all());
        $this->assertEqualsCanonicalizing([$kept->portfolio_id, $keptClient->portfolio_id, null], RiskScore::pluck('portfolio_id')->all());
        $this->assertModelExists($empty);

        // The upload that never had a portfolio is as it was: the advisor can
        // see it, open it and delete it.
        $this->get(route('portfolio.upload'))->assertSee(route('portfolio.file.destroy', $never->id));
        $this->get(route('file.view', $never->id))->assertOk();
        $this->delete(route('portfolio.file.destroy', $never->id))->assertSessionHas('success');
        Storage::disk('portfolios')->assertMissing($never->path);

        // A second run finds nothing.
        $this->artisan(self::COMMAND)->expectsOutputToContain('TOTAL rows: 0')->assertSuccessful();
    }

    public function test_it_refuses_without_the_exact_number_of_rows(): void
    {
        $this->deletePortfolioTheOldWay($this->fileWithReport('gone'));

        foreach ([null, '0', '2'] as $expect) {
            $this->artisan(self::COMMAND, ['--apply' => true, '--expect' => $expect])->assertFailed();
        }

        $this->assertDatabaseCount('portfolio_files', 1);
        $this->assertDatabaseCount('risk_scores', 1);
        Storage::disk('portfolios')->assertExists('reports/2026/07/gone.pdf');
        $this->assertSame([], Storage::disk('quarantine')->allFiles());
    }

    public function test_a_file_that_cannot_be_moved_keeps_its_row_and_the_next_run_finishes(): void
    {
        $stuck = $this->fileWithReport('stuck');
        $other = $this->fileWithReport('other');
        $this->deletePortfolioTheOldWay($stuck);
        $this->deletePortfolioTheOldWay($other);
        // Something is already in the place the file would be moved to.
        $this->freezeTime();
        $blocked = now()->format('Y-m-d_His').'/portfolios/'.$stuck->report_path;
        Storage::disk('quarantine')->put($blocked, 'x');

        $this->artisan(self::COMMAND, ['--apply' => true, '--expect' => '2'])->assertFailed();

        $this->assertModelMissing($other);
        $this->assertModelExists($stuck);
        Storage::disk('portfolios')->assertExists($stuck->report_path);

        $this->travel(1)->minutes();
        $this->artisan(self::COMMAND, ['--apply' => true, '--expect' => '1'])->assertSuccessful();
        $this->assertModelMissing($stuck);
    }

    public function test_zip_files_extracted_before_clients_had_portfolios_are_left_alone(): void
    {
        // 29 May to 1 June 2026: extracted files got no portfolio and failed.
        $zip = $this->fileRow($this->user, [
            'path' => '2026/05/z.zip', 'status' => PortfolioFile::STATUS_PROCESSED, 'meta' => ['extension' => 'zip', 'extracted_files_count' => 1],
        ]);
        $this->uploadThatNeverHadAPortfolio('2026/05/a.csv')->update(['meta' => ['extracted_from_zip_id' => $zip->id]]);
        $this->uploadThatNeverHadAPortfolio('2026/05/b.csv', stored: false);
        Storage::disk('portfolios')->put('2026/05/z.zip', 'x');

        $this->get(route('file.view', $zip->id))->assertOk();
        $this->artisan(self::COMMAND)
            ->expectsOutputToContain('TOTAL rows: 0')
            ->expectsOutputToContain('still stored: 1 (2.0 KB)')
            ->expectsOutputToContain('file already gone: 1')
            ->assertSuccessful();
    }
}
