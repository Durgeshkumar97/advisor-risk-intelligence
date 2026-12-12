<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Jobs\ProcessPortfolioFile;
use App\Models\ClientIntake;
use App\Models\PortfolioFile;
use App\Models\User;
use App\Services\StockRiskService;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * An advisor with one file of every type the app stores. The ZIP goes through
 * the real jobs, so the extracted files, reports and bundle are where the app
 * puts them. All names and figures are invented.
 */
trait MakesUserFiles
{
    private function fakeStorage(): void
    {
        Mail::fake();
        Storage::fake('local');
        Storage::fake('portfolios');
        Storage::fake('quarantine');
        config(['filesystems.default' => 'local']);
        $this->mock(StockRiskService::class)->shouldReceive('classifyBatch')->andReturn([]);
    }

    /** One ZIP of two clients: 1 upload, 2 extracted files, 2 reports, 1 bundle, and 1 signup document. */
    private function userWithEveryFileType(string $email): User
    {
        $user = User::factory()->create(['email' => $email]);
        $csv = "Scheme Name,ISIN,Units,Invested Value,Current Value\nExample Gilt Fund,,10,1000,1100\n";
        $path = now()->format('Y/m').'/'.Str::uuid().'.zip';

        Storage::disk('portfolios')->makeDirectory(dirname($path));
        BrokerExportFixtures::zip(Storage::disk('portfolios')->path($path), ['Client One/a.csv' => $csv, 'Client Two/b.csv' => $csv]);

        $zip = $this->fileRow($user, ['path' => $path, 'original_name' => 'clients.zip', 'meta' => ['extension' => 'zip']]);
        ProcessPortfolioFile::dispatchSync($zip);

        $document = 'private_uploads/'.Str::random(40).'.pdf';
        Storage::disk('local')->put($document, 'signup document');
        $this->signupRow($email, $document);

        $this->assertSame(
            ['uploads' => 1, 'extracted' => 2, 'reports' => 2, 'bundles' => 1],
            [
                'uploads' => PortfolioFile::where('user_id', $user->id)->whereNull('meta->extracted_from_zip_id')->count(),
                'extracted' => PortfolioFile::where('user_id', $user->id)->whereNotNull('meta->extracted_from_zip_id')->count(),
                'reports' => PortfolioFile::where('user_id', $user->id)->whereNotNull('report_path')->count(),
                'bundles' => PortfolioFile::where('user_id', $user->id)->whereNotNull('bundle_report_path')->count(),
            ],
        );

        return $user;
    }

    /** @param  array<string, mixed>  $attributes */
    private function fileRow(User $user, array $attributes): PortfolioFile
    {
        return PortfolioFile::create($attributes + [
            'user_id' => $user->id, 'original_name' => 'holdings.csv', 'stored_name' => 'holdings.csv',
            'mime_type' => 'text/csv', 'file_size' => 1, 'status' => PortfolioFile::STATUS_PENDING, 'meta' => [],
        ]);
    }

    private function signupRow(string $email, ?string $documentPath): ClientIntake
    {
        return ClientIntake::create([
            'submission_uuid' => (string) Str::uuid(), 'name' => 'Invented Advisor', 'email' => $email,
            'whatsapp' => '9000000001', 'firm_name' => 'Invented Firm', 'document_path' => $documentPath, 'status' => 'trial',
        ]);
    }

    private function softDelete(User $user, int $daysAgo): void
    {
        $user->delete();
        $user->forceFill(['deleted_at' => now()->subDays($daysAgo)])->save();
    }

    /** @return list<string> every file on both disks, as "disk:path" */
    private function storedFiles(): array
    {
        return collect(['local', 'portfolios'])
            ->flatMap(fn (string $disk) => array_map(fn (string $path) => "{$disk}:{$path}", Storage::disk($disk)->allFiles()))
            ->sort()->values()->all();
    }

    /**
     * Puts a non-empty folder where the file was: the storage layer refuses to
     * delete it, whichever system user runs the tests.
     */
    private function makeUndeletable(string $disk, string $path): void
    {
        Storage::disk($disk)->delete($path);
        Storage::disk($disk)->put($path.'/stuck', 'x');
        $this->assertFalse(Storage::disk($disk)->delete($path));
    }
}
