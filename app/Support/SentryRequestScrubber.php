<?php

declare(strict_types=1);

namespace App\Support;

use Sentry\Event;

/**
 * Sentry's copy of the request, without the parts that can name someone. The
 * form itself is never read (max_request_body_size in config/sentry.php); this
 * removes the query string and the Referer header, because the set-password
 * link carries ?email=.
 *
 * Named in config/sentry.php as a class and method, not a closure, so that
 * config:cache still works.
 */
final class SentryRequestScrubber
{
    public static function beforeSend(Event $event): Event
    {
        $request = $event->getRequest();

        if ($request === []) {
            return $event;
        }

        unset($request['query_string'], $request['data'], $request['cookies']);

        if (isset($request['url'])) {
            $request['url'] = strtok($request['url'], '?');
        }

        $request['headers'] = array_filter(
            $request['headers'] ?? [],
            fn ($name) => strtolower((string) $name) !== 'referer',
            ARRAY_FILTER_USE_KEY,
        );

        $event->setRequest($request);

        return $event;
    }
}
