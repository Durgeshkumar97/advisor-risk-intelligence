<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\PortfolioFile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesUserFiles;
use Tests\TestCase;

require_once __DIR__.'/../Support/SharedFixtures.php';

/**
 * Deleting one client's file on the upload page also deletes the ZIP it came
 * from and the bundle: both hold a copy. The other clients keep their own.
 */
class UploadDeleteZipClientTest extends TestCase
{
    use MakesUserFiles, RefreshDatabase;

    private User $user;

    private PortfolioFile $zip;

    private PortfolioFile $deleted;

    private PortfolioFile $kept;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeStorage();

        $subscriber = activeSubscriberUser();
        $this->user = $this->userWithEveryFileType('zip@example.test');
        $subscriber->subscriptions()->update(['user_id' => $this->user->id]);
        $this->zip = PortfolioFile::whereNull('meta->extracted_from_zip_id')->sole();
        [$this->deleted, $this->kept] = PortfolioFile::whereNotNull('meta->extracted_from_zip_id')->orderBy('id')->get()->all();
        $this->actingAs($this->user)->from(route('portfolio.upload'));
    }

    /** @return list<string> */
    private function portfolioDiskFiles(): array
    {
        return Storage::disk('portfolios')->allFiles();
    }

    public function test_the_zip_and_bundle_go_and_the_other_client_keeps_its_file_and_report(): void
    {
        $this->delete(route('portfolio.file.destroy', $this->deleted->id))->assertSessionHas('success');

        $this->assertEqualsCanonicalizing([$this->kept->path, $this->kept->report_path], $this->portfolioDiskFiles());
        $this->assertSame([$this->kept->id], PortfolioFile::pluck('id')->all());
        $this->get(route('report.view', $this->kept->id))->assertOk();
        $this->get(route('file.bundle.download', $this->zip->id))->assertNotFound();
    }

    public function test_a_bundle_that_cannot_be_deleted_keeps_every_row_and_is_reported(): void
    {
        $this->makeUndeletable('portfolios', $this->zip->bundle_report_path);
        Exceptions::fake();

        $this->delete(route('portfolio.file.destroy', $this->deleted->id))->assertSessionHas('error');

        Exceptions::assertReported(fn (\RuntimeException $e) => str_contains($e->getMessage(), 'bundles=1'));
        $this->assertDatabaseCount('portfolio_files', 3);
    }

    public function test_it_is_refused_while_the_zip_is_being_processed_for_at_most_an_hour(): void
    {
        $this->zip->update(['status' => PortfolioFile::STATUS_PROCESSING]);

        $this->delete(route('portfolio.file.destroy', $this->deleted->id))->assertSessionHas('error');
        $this->assertCount(6, $this->portfolioDiskFiles());

        $this->travel(61)->minutes();
        $this->delete(route('portfolio.file.destroy', $this->deleted->id))->assertSessionHas('success');
        $this->assertSame([$this->kept->id], PortfolioFile::pluck('id')->all());
    }

    public function test_the_confirmation_says_the_zip_and_bundle_go_too(): void
    {
        $page = $this->get(route('portfolio.upload'))->assertOk()->getContent();

        // Once for each client's file, not for the ZIP itself.
        $this->assertSame(2, substr_count($page, 'The ZIP it came from and its report bundle are deleted too'));
    }
}
