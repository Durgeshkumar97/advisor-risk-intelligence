<?php

declare(strict_types=1);

namespace App\Support;

/** A stored file that no database row points to. */
final readonly class OrphanedFile
{
    public const UPLOADS = 'uploads (incl. ZIP-extracted)';

    public const OTHER = 'other';

    /**
     * A file is written before its row is committed, so one newer than this may
     * belong to an upload or a job that has not finished.
     */
    public const RECENT_SECONDS = 3600;

    public string $type;

    public function __construct(
        public string $disk,
        public string $path,
        public int $bytes,
        public int $modifiedAt,
    ) {
        $this->type = match (true) {
            str_starts_with($path, 'private_uploads/') => StoredFile::SIGNUP,
            str_starts_with($path, 'reports/') && str_ends_with($path, '-bundle.zip') => StoredFile::BUNDLE,
            str_starts_with($path, 'reports/') && str_ends_with($path, '.pdf') => StoredFile::REPORT,
            preg_match('#^\d{4}/\d{2}/[^/]+$#', $path) === 1 => self::UPLOADS,
            default => self::OTHER,
        };
    }

    public function isRecent(): bool
    {
        return $this->modifiedAt > time() - self::RECENT_SECONDS;
    }
}
