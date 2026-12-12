<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MakesUserFiles;
use Tests\TestCase;

/**
 * A free-trial signup is tied to its user by email alone, so it has to follow
 * the user to a new one: otherwise users:purge leaves it and its document.
 */
class ProfileEmailChangeSignupTest extends TestCase
{
    use MakesUserFiles, RefreshDatabase;

    public function test_the_signup_follows_the_new_email_and_is_purged_with_its_document(): void
    {
        $this->fakeStorage();
        $user = $this->userWithEveryFileType('first@example.test');
        $user->forceFill(['email_verified_at' => now()])->save();
        // The signup row keeps the email as it was typed.
        $signup = \App\Models\ClientIntake::sole();
        $signup->update(['email' => 'First@Example.Test']);
        $other = $this->signupRow('someone.else@example.test', null);

        $this->actingAs($user)->patch(route('profile.update'), ['name' => $user->name, 'email' => 'second@example.test'])
            ->assertSessionHasNoErrors();

        $this->assertSame('second@example.test', $signup->fresh()->email);
        $this->assertSame('someone.else@example.test', $other->fresh()->email);
        $this->assertSame('second@example.test', $user->fresh()->email);
        $this->assertNull($user->fresh()->email_verified_at);

        $this->softDelete(User::findOrFail($user->id), 31);
        $this->artisan('users:purge')->assertSuccessful();

        $this->assertModelMissing($signup);
        $this->assertModelExists($other);
        $this->assertSame([], $this->storedFiles());
    }
}
