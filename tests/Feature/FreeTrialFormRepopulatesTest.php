<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * After a validation error the free-trial form on the home page keeps what the
 * visitor typed, so a refused captcha does not mean typing all four fields
 * again. Values are escaped on the way back out.
 */
class FreeTrialFormRepopulatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_four_inputs_keep_their_values_after_a_validation_error(): void
    {
        Http::fake();

        $typed = [
            'advisor_name' => 'Invented Advisor',
            'whatsapp' => '+91 90000 12345',
            'email' => 'invented.advisor@example.test',
            'firm_name' => 'Invented & Co "Advisory"',
        ];

        // No Turnstile token, so validation fails and the visitor is sent back.
        $html = $this->from('/')->followingRedirects()->post('/ifa-submit', $typed)->assertOk()->getContent();

        foreach ($typed as $name => $value) {
            $this->assertMatchesRegularExpression(
                '/<input\b[^>]*\bname="'.$name.'"[^>]*\bvalue="'.preg_quote(e($value), '/').'"/s',
                $html,
                "{$name} was not repopulated"
            );
        }
    }
}
