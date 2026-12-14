<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Portfolio;
use App\Models\PortfolioFile;
use App\Models\RiskScore;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\MakesUserFiles;
use Tests\TestCase;

require_once __DIR__.'/../Support/SharedFixtures.php';

/**
 * Deleting a portfolio deletes everything held about that client at once: the
 * upload, the PDF report, the scores, and any ZIP and bundle the client is in.
 * Nothing waits for the account to be purged.
 */
class DeletePortfolioFilesTest extends TestCase
{
    use MakesUserFiles, RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeStorage();
        $this->user = activeSubscriberUser();
    }

    private function deletePortfolio(Portfolio $portfolio): TestResponse
    {
        return $this->actingAs($this->user)->delete(route('portfolio.destroy', $portfolio->id));
    }

    /** A portfolio with one processed upload, its report and its score. */
    private function portfolioWithReport(string $name): Portfolio
    {
        $portfolio = Portfolio::create(['user_id' => $this->user->id, 'name' => $name]);
        $file = $this->fileRow($this->user, [
            'portfolio_id' => $portfolio->id, 'path' => "2026/12/{$name}.csv",
            'report_path' => "reports/2026/12/{$name}.pdf", 'status' => PortfolioFile::STATUS_PROCESSED,
        ]);
        Storage::disk('portfolios')->put($file->path, 'x');
        Storage::disk('portfolios')->put($file->report_path, 'x');
        RiskScore::create(['user_id' => $this->user->id, 'portfolio_id' => $portfolio->id, 'score' => 40, 'generated_at' => now()]);

        return $portfolio;
    }

    public function test_the_upload_report_and_scores_go_and_another_portfolio_keeps_its_own(): void
    {
        $kept = $this->portfolioWithReport('kept');
        $deleted = $this->portfolioWithReport('deleted');
        $fileId = $deleted->files()->sole()->id;

        $this->deletePortfolio($deleted)->assertRedirect(route('portfolio.manage'))->assertSessionHas('success');

        $this->assertSame(['portfolios:2026/12/kept.csv', 'portfolios:reports/2026/12/kept.pdf'], $this->storedFiles());
        $this->assertModelMissing($deleted);
        $this->assertSame([$kept->id], PortfolioFile::pluck('portfolio_id')->all());
        $this->assertSame([$kept->id], RiskScore::pluck('portfolio_id')->all());
        $this->get(route('report.view', $fileId))->assertNotFound();
    }

    public function test_a_client_from_a_zip_takes_the_bundle_and_the_zip_but_not_the_other_client(): void
    {
        $this->user = $this->zipUser();
        [$deleted, $kept] = Portfolio::where('user_id', $this->user->id)->orderBy('id')->get()->all();
        $keptFile = $kept->files()->sole();

        $this->deletePortfolio($deleted)->assertSessionHas('success');

        // The other client's own file and report, and the advisor's signup document.
        $this->assertEqualsCanonicalizing(
            ["portfolios:{$keptFile->path}", "portfolios:{$keptFile->report_path}"],
            array_values(array_filter($this->storedFiles(), fn (string $file) => str_starts_with($file, 'portfolios:'))),
        );
        $this->assertCount(3, $this->storedFiles());
        $this->assertSame([$keptFile->id], PortfolioFile::pluck('id')->all());
        $this->assertModelExists($kept);
        $this->get(route('report.view', $keptFile->id))->assertOk();

        // The ZIP is already gone; the last client can still be deleted.
        $this->deletePortfolio($kept)->assertSessionHas('success');
        $this->assertCount(1, $this->storedFiles());
        $this->assertDatabaseCount('portfolio_files', 0);
    }

    public function test_a_file_that_cannot_be_deleted_keeps_every_row_and_is_reported(): void
    {
        $portfolio = $this->portfolioWithReport('stuck');
        $this->makeUndeletable('portfolios', 'reports/2026/12/stuck.pdf');
        Exceptions::fake();

        $this->deletePortfolio($portfolio)->assertRedirect(route('portfolio.manage'))->assertSessionHas('error');

        Exceptions::assertReported(fn (\RuntimeException $e) => str_contains($e->getMessage(), 'reports=1'));
        $this->assertModelExists($portfolio);
        $this->assertSame($portfolio->id, PortfolioFile::sole()->portfolio_id);
        $this->assertSame(1, RiskScore::count());

        // Once the file can be deleted, trying again finishes the job.
        Storage::disk('portfolios')->deleteDirectory('reports/2026/12/stuck.pdf');
        $this->deletePortfolio($portfolio)->assertSessionHas('success');
        $this->assertSame([], $this->storedFiles());
        $this->assertDatabaseCount('portfolio_files', 0);
    }

    public function test_a_bundle_that_cannot_be_deleted_keeps_the_client_and_the_zip_row(): void
    {
        $this->user = $this->zipUser();
        $bundle = PortfolioFile::whereNotNull('bundle_report_path')->sole()->bundle_report_path;
        $this->makeUndeletable('portfolios', $bundle);

        $this->deletePortfolio(Portfolio::where('user_id', $this->user->id)->firstOrFail())->assertSessionHas('error');

        $this->assertDatabaseCount('portfolio_files', 3);
        $this->assertSame(2, Portfolio::where('user_id', $this->user->id)->whereHas('files')->count());
    }

    public function test_it_is_refused_while_the_file_or_its_zip_is_being_processed(): void
    {
        $portfolio = $this->portfolioWithReport('busy');
        $file = $portfolio->files()->sole();
        $zip = $this->fileRow($this->user, ['path' => '2026/12/z.zip', 'status' => PortfolioFile::STATUS_PROCESSING]);

        $file->update(['meta' => ['extracted_from_zip_id' => $zip->id]]);
        $this->deletePortfolio($portfolio)->assertSessionHas('error');

        $zip->update(['status' => PortfolioFile::STATUS_PROCESSED]);
        $file->update(['status' => PortfolioFile::STATUS_PROCESSING]);
        $this->deletePortfolio($portfolio)->assertSessionHas('error');

        $this->assertModelExists($portfolio);
        $this->assertCount(2, $this->storedFiles());
    }

    public function test_a_file_stuck_in_processing_for_an_hour_no_longer_blocks_it(): void
    {
        $portfolio = $this->portfolioWithReport('stale');
        $portfolio->files()->update(['status' => PortfolioFile::STATUS_PROCESSING, 'updated_at' => now()->subMinutes(61)]);

        $this->deletePortfolio($portfolio)->assertSessionHas('success');

        $this->assertModelMissing($portfolio);
        $this->assertSame([], $this->storedFiles());
    }

    /** A subscriber with a ZIP of two clients, put through the real jobs. */
    private function zipUser(): User
    {
        $user = $this->userWithEveryFileType('zip@example.test');
        $this->user->subscriptions()->update(['user_id' => $user->id]);

        return $user;
    }
}
