<?php

declare(strict_types=1);

namespace App\Support;

use DateInterval;
use DateTimeInterface;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\URL;

/**
 * Absolute links that leave the request, such as a password-reset or magic
 * login mail. The host comes from APP_URL, not from the incoming Host header.
 */
final class CanonicalUrl
{
    public static function route(string $name, mixed $parameters = []): string
    {
        return self::withCanonicalRoot(fn (): string => route($name, $parameters));
    }

    public static function to(string $path): string
    {
        return self::withCanonicalRoot(fn (): string => url($path));
    }

    public static function signedRoute(string $name, mixed $parameters = []): string
    {
        return self::withCanonicalRoot(fn (): string => URL::signedRoute($name, $parameters));
    }

    /**
     * @param  DateTimeInterface|DateInterval|int  $expiration
     */
    public static function temporarySignedRoute(string $name, mixed $expiration, mixed $parameters = []): string
    {
        return self::withCanonicalRoot(
            fn (): string => URL::temporarySignedRoute($name, $expiration, $parameters)
        );
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private static function withCanonicalRoot(callable $callback): mixed
    {
        $root = rtrim((string) config('app.url'), '/');
        if ($root === '') {
            return $callback();
        }

        $urls = app('url');
        $previousRoot = null;
        $previousScheme = null;
        if ($urls instanceof UrlGenerator) {
            $forcedRoot = (new \ReflectionProperty($urls, 'forcedRoot'))->getValue($urls);
            $previousRoot = is_string($forcedRoot) ? $forcedRoot : null;
            $forcedScheme = (new \ReflectionProperty($urls, 'forceScheme'))->getValue($urls);
            $previousScheme = is_string($forcedScheme) ? $forcedScheme : null;
        }
        $urls->forceRootUrl($root);
        $scheme = parse_url($root, PHP_URL_SCHEME);
        if (is_string($scheme) && $scheme !== '') {
            // formatRoot берёт схему из запроса, а не из forced root.
            $urls->forceScheme($scheme);
        }

        try {
            return $callback();
        } finally {
            $urls->forceRootUrl($previousRoot);
            $urls->forceScheme(is_string($previousScheme) ? preg_replace('~://$~', '', $previousScheme) : null);
        }
    }
}
