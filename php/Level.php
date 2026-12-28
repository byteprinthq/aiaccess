<?php

declare(strict_types=1);

namespace AiAccess;

use Pterodactyl\Models\User;

/** How much a connection may do. A level only takes away: the panel's own rights are checked with every step as well. */
final class Level
{
    public const array ALL = ['look', 'work', 'everything', 'panel'];

    /** Groups of steps a person can switch off one by one, and the level each of them begins with. */
    public const array GROUPS = [
        'console' => 'look', 'files_read' => 'look', 'power' => 'work', 'commands' => 'work', 'files' => 'work', 'settings' => 'work', 'schedules' => 'work', 'backups' => 'work', 'extensions' => 'work',
        'restore' => 'everything', 'delete' => 'everything', 'databases' => 'everything', 'people' => 'everything', 'reinstall' => 'everything',
        'panel_servers' => 'panel', 'panel_users' => 'panel', 'panel_nodes' => 'panel', 'panel_eggs' => 'panel',
    ];

    public static function has(string $level, string $needed): bool
    {
        return self::number($level) >= self::number($needed);
    }

    public static function number(string $level): int
    {
        $number = array_search($level, self::ALL, true);

        // What is not known is nothing.
        return $number === false ? -1 : $number;
    }

    /** The highest level this person may give away right now. */
    public static function highest(User $user): string
    {
        $most = (string) Rules::get('level');
        $most = in_array($most, ['look', 'work', 'everything'], true) ? $most : 'look';

        return $most === 'everything' && $user->root_admin && Rules::get('panel') ? 'panel' : $most;
    }

    public static function lower(string $one, string $two): string
    {
        return self::has($one, $two) ? $two : $one;
    }

    /** @return list<array{id: string, name: string, about: string}> the levels up to this one, in words */
    public static function said(string $highest): array
    {
        return array_map(fn (string $one): array => ['id' => $one, 'name' => Rules::say("level_$one"), 'about' => Rules::say("level_{$one}_about")], array_values(array_filter(self::ALL, fn (string $one): bool => self::has($highest, $one))));
    }

    /** @return list<array{id: string, level: string, name: string}> */
    public static function groups(): array
    {
        return array_map(fn (string $one, string $level): array => ['id' => $one, 'level' => $level, 'name' => Rules::say("group_$one")], array_keys(self::GROUPS), array_values(self::GROUPS));
    }
}
