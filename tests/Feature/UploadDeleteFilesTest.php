<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\PortfolioFile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesUserFiles;
use Tests\TestCase;

require_once __DIR__.'/../Support/SharedFixtures.php';

/**
 * Deleting a file on the upload page deletes its report and bundle too. The row
 * is the only record of them, so afterwards not even users:purge could.
 */
class UploadDeleteFilesTest extends TestCase
{
    use MakesUserFiles, RefreshDatabase;

    private User $user;

    private PortfolioFile $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeStorage();

        $this->user = activeSubscriberUser();
        $this->file = $this->fileRow($this->user, [
            'path' => '2026/12/a.zip',
            'report_path' => 'reports/2026/12/a.pdf',
            'bundle_report_path' => 'reports/2026/12/a-bundle.zip',
            'status' => PortfolioFile::STATUS_PROCESSED,
        ]);
        foreach (['2026/12/a.zip', 'reports/2026/12/a.pdf', 'reports/2026/12/a-bundle.zip', 'reports/2026/12/other.pdf'] as $path) {
            Storage::disk('portfolios')->put($path, 'x');
        }
    }

    public function test_the_report_and_bundle_go_with_the_upload_and_other_files_stay(): void
    {
        $this->actingAs($this->user)->delete(route('portfolio.file.destroy', $this->file->id))
            ->assertRedirect(route('portfolio.upload'))->assertSessionHas('success');

        $this->assertSame(['portfolios:reports/2026/12/other.pdf'], $this->storedFiles());
        $this->assertModelMissing($this->file);
    }

    public function test_the_row_stays_when_a_file_cannot_be_deleted(): void
    {
        $this->makeUndeletable('portfolios', 'reports/2026/12/a.pdf');

        $this->actingAs($this->user)->from(route('portfolio.upload'))
            ->delete(route('portfolio.file.destroy', $this->file->id))
            ->assertSessionHas('error');

        $this->assertModelExists($this->file);
    }
}
