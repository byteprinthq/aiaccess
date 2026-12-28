<?php

declare(strict_types=1);

namespace AiAccess;

/** Our own addresses. They come from the panel's setting alone, never from what a request says about itself. */
final class Address
{
    public static function root(): string
    {
        return rtrim((string) config('app.url'), '/');
    }

    /** A sign-in only goes over https. This computer itself is the one exception, for trying it out. */
    public static function usable(): bool
    {
        $parts = parse_url(self::root());

        return is_array($parts) && isset($parts['host']) && (($parts['scheme'] ?? '') === 'https' || (($parts['scheme'] ?? '') === 'http' && self::isHere($parts['host'])));
    }

    public static function isHere(string $host): bool
    {
        return in_array(strtolower($host), ['localhost', '127.0.0.1', '[::1]', '::1'], true);
    }

    /** What tokens are bound to. */
    public static function mcp(): string
    {
        return self::root().'/mcp';
    }

    public static function resource(): string
    {
        return self::root().'/mcp/resource';
    }

    public static function origin(): string
    {
        return Outside::origin(self::root());
    }
}
