<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ClientIntake;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * users:purge removes the document uploaded with a free-trial signup, not only
 * the row that points at it: once the row is gone nothing else knows the path.
 *
 * The signup goes through the real form, so the file is where the app puts it.
 * All names and emails are invented.
 */
class PurgeDeletedUsersDocumentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Notification::fake();
        Storage::fake(config('filesystems.default'));
        Storage::fake('portfolios');
        Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => true])]);

        Plan::create([
            'name' => 'Starter', 'slug' => 'starter', 'price' => 0, 'duration_days' => 30,
            'portfolio_limit' => 1, 'trial_days' => 14, 'is_active' => true,
        ]);
    }

    /** Signs up with a document and returns the stored path. */
    private function signUp(string $email, string $whatsapp): string
    {
        $this->post(route('ifa.submit'), [
            'advisor_name' => 'Invented Advisor', 'email' => $email, 'whatsapp' => $whatsapp,
            'firm_name' => 'Invented Firm', 'cf-turnstile-response' => 'token',
            'document' => UploadedFile::fake()->create('holdings.pdf', 10, 'application/pdf'),
        ])->assertRedirect(route('onboarding'));
        auth()->logout();

        $path = ClientIntake::where('email', $email)->value('document_path');
        $this->assertNotEmpty($path);
        Storage::assertExists($path);

        return $path;
    }

    private function softDelete(string $email, int $daysAgo): User
    {
        $user = User::where('email', $email)->firstOrFail();
        $user->delete();
        $user->forceFill(['deleted_at' => now()->subDays($daysAgo)])->save();

        return $user;
    }

    public function test_the_signup_document_is_gone_from_disk_after_the_purge_and_other_documents_stay(): void
    {
        $purged = $this->signUp('purged@example.test', '9000000001');
        $recent = $this->signUp('recent@example.test', '9000000002');
        $live = $this->signUp('live@example.test', '9000000003');
        $user = $this->softDelete('purged@example.test', 31);
        $this->softDelete('recent@example.test', 29);

        $this->artisan('users:purge')->assertSuccessful();

        Storage::assertMissing($purged);
        $this->assertNull(User::withTrashed()->find($user->id));
        $this->assertDatabaseMissing('client_intakes', ['email' => 'purged@example.test']);

        Storage::assertExists([$recent, $live]);
        $this->assertDatabaseCount('client_intakes', 2);
    }

    public function test_a_signup_typed_with_capitals_is_purged_with_its_document(): void
    {
        // The signup row keeps "Asha@Example.Test"; the user row holds it in lower case.
        $path = $this->signUp('Asha@Example.Test', '9000000001');
        $this->softDelete('asha@example.test', 31);

        $this->artisan('users:purge')->assertSuccessful();

        Storage::assertMissing($path);
        $this->assertDatabaseCount('client_intakes', 0);
    }

    public function test_a_dry_run_counts_the_document_and_deletes_nothing(): void
    {
        $path = $this->signUp('purged@example.test', '9000000001');
        $this->softDelete('purged@example.test', 31);

        $this->artisan('users:purge', ['--dry-run' => true])
            ->expectsOutputToContain('signup_documents=1')
            ->assertSuccessful();

        Storage::assertExists($path);
        $this->assertDatabaseCount('client_intakes', 1);
    }

    public function test_a_document_already_missing_does_not_block_the_purge(): void
    {
        $path = $this->signUp('purged@example.test', '9000000001');
        $user = $this->softDelete('purged@example.test', 31);
        Storage::delete($path);

        $this->artisan('users:purge')->assertSuccessful();

        $this->assertNull(User::withTrashed()->find($user->id));
    }

    public function test_when_the_document_cannot_be_deleted_the_rows_stay_for_the_next_run(): void
    {
        $path = $this->signUp('purged@example.test', '9000000001');
        $user = $this->softDelete('purged@example.test', 31);
        // A non-empty folder in its place: the storage layer refuses to delete it.
        Storage::delete($path);
        Storage::put($path.'/stuck', 'x');

        $this->artisan('users:purge')->expectsOutputToContain("Failed to purge user #{$user->id}");

        $this->assertNotNull(User::withTrashed()->find($user->id));
        $this->assertDatabaseCount('client_intakes', 1);
    }
}
