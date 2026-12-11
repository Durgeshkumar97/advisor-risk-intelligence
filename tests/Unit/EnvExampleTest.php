<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * .env.example is what a fresh clone (and CI) copies to .env, so it must name
 * every key config/ reads, and it must never carry a real secret: the repo is
 * public.
 */
class EnvExampleTest extends TestCase
{
    private const ROOT = __DIR__.'/../..';

    /** Keys whose value must be empty in the example. */
    private const SECRETS = [
        'APP_KEY',
        'DB_PASSWORD',
        'MAIL_PASSWORD',
        'RAZORPAY_KEY',
        'RAZORPAY_SECRET',
        'RAZORPAY_WEBHOOK_SECRET',
        'SENTRY_LARAVEL_DSN',
        'TURNSTILE_SECRET_KEY',
        'TURNSTILE_SITE_KEY',
    ];

    public function test_it_names_every_env_key_that_config_reads(): void
    {
        $missing = array_values(array_diff($this->configKeys(), array_keys($this->exampleKeys())));

        $this->assertSame([], $missing, '.env.example is missing: '.implode(', ', $missing));
    }

    public function test_it_carries_no_secret_values(): void
    {
        $keys = $this->exampleKeys();

        foreach (self::SECRETS as $key) {
            $this->assertArrayHasKey($key, $keys, "{$key} is not in .env.example");
            $this->assertSame('', $keys[$key], "{$key} must be empty in .env.example");
        }
    }

    /** @return list<string> */
    private function configKeys(): array
    {
        $keys = [];

        foreach (glob(self::ROOT.'/config/*.php') as $file) {
            // \s* spans newlines, so multi-line env(\n 'KEY', ...) calls count too.
            preg_match_all("/\\benv\\(\\s*'([A-Z0-9_]+)'/", (string) file_get_contents($file), $m);
            $keys = [...$keys, ...$m[1]];
        }

        $keys = array_values(array_unique($keys));
        sort($keys);

        return $keys;
    }

    /**
     * KEY=value lines, commented-out (# KEY=value) included: an optional key
     * documented with its default counts as named.
     *
     * @return array<string, string>
     */
    private function exampleKeys(): array
    {
        $path = self::ROOT.'/.env.example';
        $this->assertFileExists($path);

        $keys = [];

        foreach (file($path, FILE_IGNORE_NEW_LINES) as $line) {
            if (preg_match('/^\s*#?\s*([A-Z0-9_]+)=(.*)$/', $line, $m)) {
                $keys[$m[1]] ??= trim($m[2], " \t\"'");
            }
        }

        return $keys;
    }
}
