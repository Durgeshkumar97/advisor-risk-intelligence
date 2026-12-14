<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Log\Logger;
use Monolog\LogRecord;

/**
 * Takes credentials out of URLs: the login, set-password and verify-email
 * links each work for whoever holds them. Used on everything sent to Sentry,
 * on exception messages, and (as a log channel "tap") on every log line.
 *
 * A new route with a token in its path has to be added to PATHS;
 * UrlTokenPrivacyTest fails until it is.
 */
final class UrlTokenScrubber
{
    /** The character before a URL segment ends; "{" is a route's own "{token}". */
    private const SEGMENT = '(?!\{)[^\/?#&\s"\'<>\\\\)]+';

    private const PATHS = [
        '/((?:auto-login|reset-password)\/)'.self::SEGMENT.'/i',
        '/(verify-email\/[^\/\s]+\/)'.self::SEGMENT.'/i',
    ];

    private const PARAMETERS = '/([?&;](?:token|signature)=)[^&#\s"\'<>]+/i';

    private const EMAIL_PARAMETER = '/([?&;]email=)[^&#\s"\'<>]+/i';

    public static function text(string $text): string
    {
        return preg_replace(
            [...self::PATHS, self::PARAMETERS, self::EMAIL_PARAMETER],
            ['$1[token]', '$1[token]', '$1[token]', '$1[email]'],
            $text,
        ) ?? '[text could not be checked for tokens]';
    }

    /** Every string inside arrays, at any depth. Objects and numbers are returned as they are. */
    public static function deep(mixed $value): mixed
    {
        return match (true) {
            is_string($value) => self::text($value),
            is_array($value) => array_map(self::deep(...), $value),
            default => $value,
        };
    }

    /** Laravel calls this for each log channel that lists the class under "tap". */
    public function __invoke(Logger $logger): void
    {
        $logger->getLogger()->pushProcessor(fn (LogRecord $record) => $record->with(
            message: self::text($record->message),
            context: self::deep($record->context),
        ));
    }
}
