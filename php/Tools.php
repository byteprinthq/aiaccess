<?php

declare(strict_types=1);

namespace AiAccess;

use AiAccess\Tools\Doing;
use AiAccess\Tools\Look;
use AiAccess\Tools\Panel;
use AiAccess\Tools\Whole;

/** All tools there are, and which of them one connection gets to see. */
final class Tools
{
    /** @var array<string, Tool>|null */
    private static ?array $all = null;

    /** @return array<string, Tool> always in the same order */
    public static function all(): array
    {
        return self::$all ??= array_column([...Look::all(), ...Doing::all(), ...Whole::all(), ...Bridge::all(), ...Panel::all()], null, 'name');
    }

    public static function known(string $name): ?Tool
    {
        return self::all()[$name] ?? null;
    }

    /** @return list<Tool> */
    public static function of(Gate $gate): array
    {
        return array_values(array_filter(self::all(), fn (Tool $one): bool => $one->open($gate)));
    }
}
