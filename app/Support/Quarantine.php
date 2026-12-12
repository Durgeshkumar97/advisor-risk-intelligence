<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

/**
 * Orphaned files set aside before they are deleted, one folder per run:
 * {date_time}/{disk}/{original path}. A file can be put back by hand from that.
 *
 * Age counts from the folder's name, the time of the move: moving a file does
 * not change its own date, which is usually months old.
 */
class Quarantine
{
    public const DISK = 'quarantine';

    public const KEEP_DAYS = 7;

    private const NAME_FORMAT = 'Y-m-d_His';

    public function newBatch(): string
    {
        return now()->format(self::NAME_FORMAT);
    }

    /** A rename, so the file is never in two places or in none. */
    public function take(OrphanedFile $file, string $batch): bool
    {
        $target = "{$batch}/{$file->disk}/{$file->path}";
        $quarantine = Storage::disk(self::DISK);

        return ! $quarantine->exists($target)
            && $quarantine->makeDirectory(dirname($target))
            && @rename(Storage::disk($file->disk)->path($file->path), $quarantine->path($target));
    }

    /**
     * Only folders this class named; anything else there is never touched.
     *
     * @return array<string, array{files: int, bytes: int, expired: bool}>
     */
    public function batches(): array
    {
        $batches = [];

        foreach (Storage::disk(self::DISK)->directories() as $name) {
            $movedAt = $this->movedAt($name);

            if ($movedAt === null) {
                continue;
            }

            $files = Storage::disk(self::DISK)->allFiles($name);

            $batches[$name] = [
                'files' => count($files),
                'bytes' => array_sum(array_map(fn (string $path) => Storage::disk(self::DISK)->size($path), $files)),
                'expired' => $movedAt->lessThan(now()->subDays(self::KEEP_DAYS)),
            ];
        }

        return $batches;
    }

    public function delete(string $batch): bool
    {
        return Storage::disk(self::DISK)->deleteDirectory($batch);
    }

    private function movedAt(string $name): ?CarbonImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}_\d{6}$/', $name) !== 1) {
            return null;
        }

        $movedAt = CarbonImmutable::createFromFormat(self::NAME_FORMAT, $name);

        return $movedAt->format(self::NAME_FORMAT) === $name ? $movedAt : null;
    }
}
