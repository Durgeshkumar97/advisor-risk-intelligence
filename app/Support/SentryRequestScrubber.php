<?php

declare(strict_types=1);

namespace App\Support;

use Sentry\Breadcrumb;
use Sentry\Event;

/**
 * The last step before anything is sent to Sentry.
 *
 * From the copy of the request it removes the parts that can name someone. The
 * form itself is never read (max_request_body_size in config/sentry.php); this
 * removes the query string and the Referer header, because the set-password
 * link carries ?email=. From the whole event it removes tokens in URLs.
 *
 * Named in config/sentry.php as a class and method, not a closure, so that
 * config:cache still works. Renaming it breaks a server whose cached config
 * still has the old name.
 */
final class SentryRequestScrubber
{
    public static function beforeSend(Event $event): Event
    {
        self::scrubRequest($event);
        self::scrubTokens($event);

        return $event;
    }

    private static function scrubRequest(Event $event): void
    {
        $request = $event->getRequest();

        if ($request === []) {
            return;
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

        $event->setRequest(UrlTokenScrubber::deep($request));
    }

    private static function scrubTokens(Event $event): void
    {
        if ($event->getTransaction() !== null) {
            $event->setTransaction(UrlTokenScrubber::text($event->getTransaction()));
        }

        if ($event->getMessage() !== null) {
            $event->setMessage(
                UrlTokenScrubber::text($event->getMessage()),
                UrlTokenScrubber::deep($event->getMessageParams()),
                UrlTokenScrubber::deep($event->getMessageFormatted()),
            );
        }

        foreach ($event->getExceptions() as $exception) {
            $exception->setValue(UrlTokenScrubber::text($exception->getValue()));
        }

        $event->setBreadcrumb(array_map(self::breadcrumb(...), $event->getBreadcrumbs()));
        $event->setExtra(UrlTokenScrubber::deep($event->getExtra()));
        $event->setTags(UrlTokenScrubber::deep($event->getTags()));

        foreach ($event->getContexts() as $name => $context) {
            $event->setContext($name, UrlTokenScrubber::deep($context));
        }

        // Performance traces only: one span for each query, view and request.
        foreach ($event->getSpans() as $span) {
            $span->setDescription(UrlTokenScrubber::deep($span->getDescription()));
            $span->setData(UrlTokenScrubber::deep($span->getData()));
        }
    }

    private static function breadcrumb(Breadcrumb $breadcrumb): Breadcrumb
    {
        if ($breadcrumb->getMessage() !== null) {
            $breadcrumb = $breadcrumb->withMessage(UrlTokenScrubber::text($breadcrumb->getMessage()));
        }

        foreach ($breadcrumb->getMetadata() as $name => $value) {
            $breadcrumb = $breadcrumb->withMetadata((string) $name, UrlTokenScrubber::deep($value));
        }

        return $breadcrumb;
    }
}
