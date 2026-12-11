<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A form submitted before the Turnstile widget produced a token used to show
 * Laravel's default "The cf-turnstile-response field is required." Both
 * captcha-guarded forms now show the same plain sentence instead.
 */
class TurnstileMissingTokenMessageTest extends TestCase
{
    use RefreshDatabase;

    private const FRIENDLY = 'Please complete the security check, then submit again.';

    protected function setUp(): void
    {
        parent::setUp();

        // A missing token must be refused before Cloudflare is ever asked.
        Http::fake();
    }

    public function test_register_without_a_token_shows_the_friendly_message(): void
    {
        $page = $this->from('/register')->followingRedirects()->post('/register', [
            'name' => 'Invented Advisor',
            'email' => 'invented.advisor@example.test',
            'password' => 'A-long-Unused-passphrase-42',
            'password_confirmation' => 'A-long-Unused-passphrase-42',
        ])->assertOk();

        $page->assertSee(self::FRIENDLY);
        $page->assertDontSee('cf-turnstile-response field');
        Http::assertNothingSent();
    }

    public function test_the_free_trial_form_without_a_token_shows_the_friendly_message(): void
    {
        $page = $this->from('/')->followingRedirects()->post('/ifa-submit', [
            'advisor_name' => 'Invented Advisor',
            'whatsapp' => '+91 90000 12345',
            'email' => 'invented.advisor@example.test',
            'firm_name' => 'Invented Advisory',
        ])->assertOk();

        $page->assertSee(self::FRIENDLY);
        $page->assertDontSee('cf-turnstile-response field');
        Http::assertNothingSent();
    }
}
