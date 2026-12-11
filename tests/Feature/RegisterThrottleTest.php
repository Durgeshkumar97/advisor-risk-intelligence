<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * POST /register is limited to 5 attempts a minute per IP by the named
 * "register" limiter. Named, because an unnamed `throttle:5,1` keys only on
 * the caller's IP and so shares one counter with every other unnamed
 * throttle: a visitor who had just used forgot-password would be refused a
 * sign-up they never attempted.
 */
class RegisterThrottleTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_sixth_registration_attempt_in_a_minute_gets_429(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->post('/register', [])->assertRedirect();
        }

        $this->post('/register', [])->assertStatus(429);
    }

    public function test_the_register_limit_has_a_counter_of_its_own(): void
    {
        // Spend the shared per-IP budget of the unnamed throttle:5,1.
        for ($i = 1; $i <= 5; $i++) {
            $this->post('/forgot-password', ['email' => 'nobody@example.test']);
        }

        for ($i = 1; $i <= 5; $i++) {
            $this->post('/register', [])->assertRedirect();
        }

        $this->post('/register', [])->assertStatus(429);
    }
}
