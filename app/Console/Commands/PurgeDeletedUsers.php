<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\StoredFile;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class PurgeDeletedUsers extends Command
{
    protected $signature = 'users:purge
                            {--dry-run : List affected users, files and related records without deleting anything}';

    protected $description = 'Permanently delete users soft-deleted more than 30 days ago, plus their files and related records.';

    /**
     * Accounts soft-deleted on or before this many days ago are purged.
     */
    private const RETENTION_DAYS = 30;

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $cutoff = now()->subDays(self::RETENTION_DAYS);

        $users = User::onlyTrashed()
            ->where('deleted_at', '<=', $cutoff)
            ->get();

        if ($users->isEmpty()) {
            $this->info('No users past the 30-day retention window. Nothing to purge.');

            return Command::SUCCESS;
        }

        $this->info(sprintf(
            '%s %d user(s) deleted on or before %s.',
            $dryRun ? '[DRY RUN] Found' : 'Purging',
            $users->count(),
            $cutoff->toDateTimeString(),
        ));

        $purged = 0;
        $failed = 0;

        foreach ($users as $user) {
            if ($dryRun) {
                $this->reportDryRun($user);

                continue;
            }

            try {
                // One transaction per user: a partial failure rolls back this
                // user's deletions entirely rather than leaving orphaned records.
                $files = DB::transaction(function () use ($user, $cutoff): ?array {
                    // The list above may be minutes old. Someone who came back
                    // since then must not lose their files.
                    $stillDeleted = User::onlyTrashed()
                        ->whereKey($user->id)
                        ->where('deleted_at', '<=', $cutoff)
                        ->lockForUpdate()
                        ->first();

                    return $stillDeleted === null ? null : $this->purgeUser($stillDeleted);
                });

                if ($files === null) {
                    $this->warn("Skipped user #{$user->id}: no longer deleted.");

                    continue;
                }

                // Hash the email — never log PII in plain text.
                Log::info('PurgeDeletedUsers: purged user', [
                    'id' => $user->id,
                    'email_hash' => hash('sha256', $user->email),
                    'files' => $files,
                ]);

                $purged++;
            } catch (Throwable $e) {
                Log::error('PurgeDeletedUsers: failed to purge user', [
                    'id' => $user->id,
                    'email_hash' => hash('sha256', $user->email),
                    'error' => $e->getMessage(),
                ]);

                $this->error("Failed to purge user #{$user->id}: {$e->getMessage()}");

                $failed++;
            }
        }

        if ($dryRun) {
            $this->info(sprintf('[DRY RUN] Would purge %d user(s) past 30-day retention window.', $users->count()));

            return Command::SUCCESS;
        }

        $this->info("Purged {$purged} user(s) past 30-day retention window.");

        // Non-zero, so the scheduler reports it: a user who cannot be purged is
        // retried every night, and nobody would otherwise be told.
        return $failed === 0 ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * Hard-delete a single user: their files, then every record tied to them.
     *
     * Files go first because the rows are the only record of where they are. If
     * one cannot be deleted this throws with every row still in place, and the
     * next run tries again.
     *
     * Row order = children before parents, so we never trip an FK constraint
     * regardless of each FK's on-delete rule. payments and risk_scores are
     * nullOnDelete (a bare forceDelete would orphan them), and client_intakes /
     * password_reset_tokens are linked by email with no FK at all — so all four
     * must be deleted explicitly here.
     *
     * @return array<string, int> files deleted, by type
     */
    private function purgeUser(User $user): array
    {
        $email = $user->email;
        $files = $this->storedFiles($user);
        $counts = $this->countFiles($files);

        $this->deleteFiles($files);

        $portfolioIds = DB::table('portfolios')->where('user_id', $user->id)->pluck('id');

        // 1. portfolio_files (FK user_id cascades, but delete explicitly)
        DB::table('portfolio_files')->where('user_id', $user->id)->delete();

        // 2. portfolio_assets (FK portfolio_id cascades from portfolios; explicit for safety)
        if ($portfolioIds->isNotEmpty()) {
            DB::table('portfolio_assets')->whereIn('portfolio_id', $portfolioIds)->delete();
        }

        // 3. portfolios
        DB::table('portfolios')->where('user_id', $user->id)->delete();

        // 4. risk_scores (nullOnDelete — must delete manually)
        DB::table('risk_scores')->where('user_id', $user->id)->delete();

        // 5. subscriptions
        DB::table('subscriptions')->where('user_id', $user->id)->delete();

        // 6. payments (nullOnDelete — delete by user_id OR email so rows whose
        //    user_id was never linked are still purged, for full PII cleanup)
        DB::table('payments')
            ->where('user_id', $user->id)
            ->orWhere('email', $email)
            ->delete();

        // 7. password_reset_tokens (keyed by email, no FK)
        DB::table('password_reset_tokens')->where('email', $email)->delete();

        // 8. client_intakes (keyed by email, no FK)
        $this->clientIntakes($email)->delete();

        // 9. the user row itself
        $user->forceDelete();

        return $counts;
    }

    /**
     * Every file the user's rows point to.
     *
     * @return list<StoredFile>
     */
    private function storedFiles(User $user): array
    {
        $portfolioFiles = DB::table('portfolio_files')
            ->where('user_id', $user->id)
            ->get(['path', 'report_path', 'bundle_report_path', 'meta'])
            ->flatMap(fn (object $row) => StoredFile::fromPortfolioFile($row));

        $signupDocuments = $this->clientIntakes($user->email)
            ->pluck('document_path')
            ->filter()
            ->map(fn (string $path) => StoredFile::fromSignupDocument($path));

        return [...$portfolioFiles, ...$signupDocuments];
    }

    /**
     * Tries every file even after one fails, so that a single stuck file does
     * not keep the others on disk as well.
     *
     * @param  list<StoredFile>  $files
     */
    private function deleteFiles(array $files): void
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

        if ($failures !== []) {
            // Counts only: an old signup document's filename can name a client.
            throw new RuntimeException('Could not delete from storage: '.$this->summarise($failures).'. Rows kept for the next run.');
        }
    }

    /**
     * @param  list<StoredFile>  $files
     * @return array<string, int>
     */
    private function countFiles(array $files): array
    {
        $counts = array_fill_keys([...StoredFile::TYPES, 'files_already_missing'], 0);

        foreach ($files as $file) {
            $counts[$file->exists() ? $file->type : 'files_already_missing']++;
        }

        return $counts;
    }

    /** @param  array<string, int>  $counts */
    private function summarise(array $counts): string
    {
        return collect($counts)
            ->map(fn ($count, $name) => "{$name}={$count}")
            ->implode(', ');
    }

    /**
     * The user's signups. The signup keeps the email as it was typed while the
     * user row holds it in lower case, and SQLite compares case-sensitively.
     */
    private function clientIntakes(string $email): Builder
    {
        return DB::table('client_intakes')->whereRaw('LOWER(email) = ?', [Str::lower($email)]);
    }

    /**
     * Report, without deleting, exactly what this user's purge would remove.
     */
    private function reportDryRun(User $user): void
    {
        $portfolioIds = DB::table('portfolios')->where('user_id', $user->id)->pluck('id');

        $counts = [
            'portfolio_files' => DB::table('portfolio_files')->where('user_id', $user->id)->count(),
            'portfolio_assets' => $portfolioIds->isNotEmpty()
                ? DB::table('portfolio_assets')->whereIn('portfolio_id', $portfolioIds)->count()
                : 0,
            'portfolios' => $portfolioIds->count(),
            'risk_scores' => DB::table('risk_scores')->where('user_id', $user->id)->count(),
            'subscriptions' => DB::table('subscriptions')->where('user_id', $user->id)->count(),
            'payments' => DB::table('payments')
                ->where('user_id', $user->id)
                ->orWhere('email', $user->email)
                ->count(),
            'password_reset_tokens' => DB::table('password_reset_tokens')->where('email', $user->email)->count(),
            'client_intakes' => $this->clientIntakes($user->email)->count(),
        ];

        $files = $this->countFiles($this->storedFiles($user));

        $this->line("  user #{$user->id} (deleted_at {$user->deleted_at->toDateTimeString()}): {$this->summarise($counts)}");
        $this->line("    files on disk: {$this->summarise($files)}");

        Log::info('PurgeDeletedUsers: [DRY RUN] would purge user', [
            'id' => $user->id,
            'email_hash' => hash('sha256', $user->email),
            'related' => $counts,
            'files' => $files,
        ]);
    }
}
