<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\QueryException;
use ReflectionProperty;
use Throwable;

/**
 * Takes personal values out of exception messages.
 *
 * A database error's message is the statement with its values filled in, so a
 * failed insert names the client, the uploaded file and the holding. That text
 * goes to the log, to Sentry and to the failed_jobs table. What is kept is
 * enough to fix the fault: the SQL state, the table and column, and the
 * statement with "?" where the values were. Tokens in URLs go as well.
 */
final class ExceptionScrubber
{
    private const EMAIL = '/[^\s<>"\'(),;:=]+@[^\s<>"\'(),;:]+\.[a-z]{2,}/iu';

    private const PAN = '/(?<![A-Z0-9])[A-Z]{5}[0-9]{4}[A-Z](?![A-Z0-9])/i';

    /** A value quoted by the database itself, as in "Duplicate entry 'x' for key 'y'". */
    private const QUOTED_BY_DATABASE = "/((?:Duplicate entry|value:?) )'.*?'(?= for | at |\\s*\\(|$)/s";

    /** Shorter values ("5", "INR") are not replaced by text search: they would match ordinary words. */
    private const SHORTEST_SEARCHED_VALUE = 4;

    /** The message to write to a log. Leaves the exception as it is. */
    public static function message(Throwable $e): string
    {
        $message = $e->getMessage();

        // An exception that wraps another often repeats its message.
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof QueryException) {
                $message = str_replace($cause->getMessage(), self::queryMessage($cause), $message);
                $message = self::withoutValues($message, $cause->getBindings());
            }
        }

        return self::redact($message);
    }

    /**
     * Rewrites the message of the exception and of everything it wraps, and
     * returns the same exception: its class, code and trace are unchanged.
     */
    public static function scrub(Throwable $e): Throwable
    {
        $chain = [];
        $bindings = [];

        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            $chain[] = [$cause, self::message($cause)];

            if ($cause instanceof QueryException) {
                $bindings = [...$bindings, ...$cause->getBindings()];
            }
        }

        foreach ($chain as [$cause, $message]) {
            (new ReflectionProperty($cause instanceof \Error ? \Error::class : \Exception::class, 'message'))
                ->setValue($cause, self::withoutValues($message, $bindings));
        }

        return $e;
    }

    private static function queryMessage(QueryException $e): string
    {
        $cause = $e->getPrevious()?->getMessage() ?? 'Database error';

        return self::withoutValues($cause, $e->getBindings())." (Connection: {$e->getConnectionName()}, SQL: {$e->getSql()})";
    }

    /** @param  array<mixed>  $values */
    private static function withoutValues(string $message, array $values): string
    {
        $message = preg_replace(self::QUOTED_BY_DATABASE, "$1'?'", $message) ?? $message;

        foreach ($values as $value) {
            if (is_string($value) && mb_strlen($value) >= self::SHORTEST_SEARCHED_VALUE) {
                $message = str_replace($value, '?', $message);
            }
        }

        return $message;
    }

    private static function redact(string $message): string
    {
        return preg_replace([self::EMAIL, self::PAN], ['[email]', '[pan]'], UrlTokenScrubber::text($message)) ?? '[message could not be checked for personal data]';
    }
}
