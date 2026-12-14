<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Storage;
use League\Flysystem\WhitespacePathNormalizer;
use Throwable;

/**
 * One file belonging to a user, as a database row refers to it.
 *
 * A stored path is not always where the file is. Two past changes moved what
 * a path means without moving the files:
 *
 *  - The 2026_06_26 migration put "portfolios/" in front of the paths already
 *    in portfolio_files, ahead of a change to the disk root that never shipped.
 *  - Until 26 May 2026 the default disk was rooted in the portfolios folder, so
 *    signup documents from before then are there.
 *
 * Deleting a file that is not there reports success, so a purge that trusted
 * the stored path alone would drop the row and leave the file. Every place the
 * file can be is therefore listed here.
 */
final readonly class StoredFile
{
    public const UPLOAD = 'uploads';

    public const EXTRACTED = 'zip_extracted';

    public const REPORT = 'reports';

    public const BUNDLE = 'bundles';

    public const SIGNUP = 'signup_documents';

    public const TYPES = [self::UPLOAD, self::EXTRACTED, self::REPORT, self::BUNDLE, self::SIGNUP];

    /** The disk portfolio files and reports are written to. */
    public const PORTFOLIOS_DISK = 'portfolios';

    /** What the 2026_06_26 migration put in front of existing paths. */
    public const MIGRATION_PREFIX = 'portfolios/';

    /**
     * @param  non-empty-list<array{disk: string, path: string}>  $locations  where the app looks first, then older places
     */
    private function __construct(
        public string $type,
        public string $path,
        public array $locations,
    ) {}

    /**
     * The files one portfolio_files row points to.
     *
     * @return list<self>
     */
    public static function fromPortfolioFile(object $row): array
    {
        $meta = is_string($row->meta) ? json_decode($row->meta, true) : $row->meta;

        $paths = [
            [empty($meta['extracted_from_zip_id']) ? self::UPLOAD : self::EXTRACTED, $row->path],
            [self::REPORT, $row->report_path],
            [self::BUNDLE, $row->bundle_report_path],
        ];

        $files = [];

        foreach ($paths as [$type, $path]) {
            if ($path === null || $path === '') {
                continue;
            }

            $normalised = self::normalise($path);
            $locations = [['disk' => self::PORTFOLIOS_DISK, 'path' => $normalised]];

            if (str_starts_with($normalised, self::MIGRATION_PREFIX)) {
                $locations[] = ['disk' => self::PORTFOLIOS_DISK, 'path' => substr($normalised, strlen(self::MIGRATION_PREFIX))];
            }

            $files[] = new self($type, $path, $locations);
        }

        return $files;
    }

    /** The document uploaded with a signup (client_intakes.document_path). */
    public static function fromSignupDocument(string $path): self
    {
        $normalised = self::normalise($path);

        return new self(self::SIGNUP, $path, [
            ['disk' => config('filesystems.default'), 'path' => $normalised],
            ['disk' => self::PORTFOLIOS_DISK, 'path' => $normalised],
        ]);
    }

    /** Whether the 2026_06_26 migration changed this path. */
    public function hasMigrationPrefix(): bool
    {
        return $this->type !== self::SIGNUP && str_starts_with($this->locations[0]['path'], self::MIGRATION_PREFIX);
    }

    public function exists(): bool
    {
        return $this->existsWhereStored() || $this->existsInOlderPlace();
    }

    /** Whether the file is where the app itself looks for it. */
    public function existsWhereStored(): bool
    {
        return $this->existsAt($this->locations[0]);
    }

    public function existsInOlderPlace(): bool
    {
        foreach (array_slice($this->locations, 1) as $location) {
            if ($this->existsAt($location)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Deletes the file from every place it can be. False if any copy could not
     * be deleted; a file that is already gone counts as deleted.
     */
    public function delete(): bool
    {
        $deleted = true;

        foreach ($this->locations as ['disk' => $disk, 'path' => $path]) {
            $deleted = Storage::disk($disk)->delete($path) && $deleted;
        }

        return $deleted;
    }

    /**
     * Tries every file even after one fails, so that a single stuck file does
     * not keep the others on disk as well.
     *
     * @param  iterable<self>  $files
     * @return array<string, int> how many could not be deleted, by type; empty when all are gone
     */
    public static function deleteAll(iterable $files): array
    {
        $failures = [];

        foreach ($files as $file) {
            try {
                $deleted = $file->delete();
            } catch (Throwable) {
                $deleted = false;
            }

            if (! $deleted) {
                $failures[$file->type] = ($failures[$file->type] ?? 0) + 1;
            }
        }

        return $failures;
    }

    /**
     * The path as the storage layer reads it, and as it lists it: "2026//07/a"
     * opens "2026/07/a". Comparing the stored text with a listing would call a
     * file that has a row an orphan.
     */
    private static function normalise(string $path): string
    {
        return (new WhitespacePathNormalizer)->normalizePath($path);
    }

    /** @param  array{disk: string, path: string}  $location */
    private function existsAt(array $location): bool
    {
        return Storage::disk($location['disk'])->exists($location['path']);
    }
}
