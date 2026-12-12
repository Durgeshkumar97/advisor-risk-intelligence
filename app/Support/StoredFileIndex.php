<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * What is on the disks, against what the database points to. Shared by the
 * audit and the quarantine, so that both mean the same thing by "orphan".
 */
class StoredFileIndex
{
    /**
     * Keyed by absolute path, because the default disk's root contains the
     * portfolios disk's and the same file must not be counted twice.
     *
     * @return array<string, array{disk: string, path: string}>
     */
    public function filesOnDisk(): array
    {
        $files = [];

        foreach (array_unique([StoredFile::PORTFOLIOS_DISK, config('filesystems.default'), 'local']) as $disk) {
            foreach (Storage::disk($disk)->allFiles() as $path) {
                if (basename($path) !== '.gitignore') {
                    $files[Storage::disk($disk)->path($path)] ??= ['disk' => $disk, 'path' => $path];
                }
            }
        }

        return $files;
    }

    /**
     * Includes soft-deleted users' rows: their files are still wanted until
     * users:purge runs.
     *
     * @return list<StoredFile>
     */
    public function filesRowsPointTo(): array
    {
        $files = [];

        foreach (DB::table('portfolio_files')->orderBy('id')->select(['id', 'path', 'report_path', 'bundle_report_path', 'meta'])->lazy() as $row) {
            array_push($files, ...StoredFile::fromPortfolioFile($row));
        }

        foreach (DB::table('client_intakes')->whereNotNull('document_path')->where('document_path', '!=', '')->pluck('document_path') as $path) {
            $files[] = StoredFile::fromSignupDocument($path);
        }

        return $files;
    }

    /**
     * List the disks BEFORE reading the rows: a file and row created in between
     * would otherwise look like an orphan.
     *
     * @param  array<string, array{disk: string, path: string}>  $onDisk
     * @param  list<StoredFile>  $rowFiles
     * @return list<OrphanedFile>
     */
    public function orphans(array $onDisk, array $rowFiles): array
    {
        $orphans = [];

        foreach (array_diff_key($onDisk, $this->referencedPaths($rowFiles)) as ['disk' => $disk, 'path' => $path]) {
            $orphans[] = new OrphanedFile($disk, $path, Storage::disk($disk)->size($path), Storage::disk($disk)->lastModified($path));
        }

        return $orphans;
    }

    /** Whether a row points to the file now, whatever an earlier list said. */
    public function hasRow(OrphanedFile $file): bool
    {
        return isset($this->referencedPaths($this->filesRowsPointTo())[Storage::disk($file->disk)->path($file->path)]);
    }

    /**
     * Every place any row's file can be, as absolute paths.
     *
     * @param  list<StoredFile>  $rowFiles
     * @return array<string, true>
     */
    private function referencedPaths(array $rowFiles): array
    {
        $paths = [];

        foreach ($rowFiles as $file) {
            foreach ($file->locations as ['disk' => $disk, 'path' => $path]) {
                $paths[Storage::disk($disk)->path($path)] = true;
            }
        }

        return $paths;
    }
}
