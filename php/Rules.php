<?php

declare(strict_types=1);

namespace AiAccess;

use Pterodactyl\Facades\Extensions;
use Pterodactyl\Http\Middleware\RequireTwoFactorAuthentication;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** What the owner of the panel decided. */
final class Rules
{
    /** Off until the owner switches it on, and administration has a switch of its own. */
    public const array DEFAULTS = [
        'on' => false, 'panel' => false, 'level' => 'everything', 'who' => 'all', 'people' => [], 'keys' => true, 'register' => true,
        'per_minute' => 60, 'at_once' => 2, 'whole' => 6, 'connections' => 10, 'days' => 90, 'keep' => 30, 'patterns' => [],
    ];

    /** @var array<string, array{int, int}> */
    public const array BETWEEN = ['per_minute' => [5, 600], 'at_once' => [1, 5], 'whole' => [1, 30], 'connections' => [1, 50], 'days' => [1, 365], 'keep' => [1, 365]];

    public static function get(string $key): mixed
    {
        return Extensions::settings('aiaccess')->get($key, self::DEFAULTS[$key]) ?? self::DEFAULTS[$key];
    }

    public static function number(string $key): int
    {
        [$min, $max] = self::BETWEEN[$key];

        return max($min, min($max, (int) self::get($key)));
    }

    /** Whether the address answers at all. */
    public static function on(): bool
    {
        return (bool) self::get('on') && Address::usable();
    }

    /** Whether this person may use it: the owner's list, and the panel's own rule about the second factor. */
    public static function lets(User $user): bool
    {
        $may = match (self::get('who')) {
            'all' => true,
            'admins' => (bool) $user->root_admin,
            'list' => in_array($user->uuid, (array) self::get('people'), true),
            default => false,
        };

        return $may && ! self::lacksFactor($user);
    }

    /** The panel asks for a second factor and this person has none. */
    public static function lacksFactor(User $user): bool
    {
        $level = (int) config('pterodactyl.auth.2fa_required');

        return ! $user->use_totp && ($level === RequireTwoFactorAuthentication::LEVEL_ALL || ($level === RequireTwoFactorAuthentication::LEVEL_ADMIN && $user->root_admin));
    }

    /** Whether the plan of a server lets an AI program work there, and up to which level. */
    public static function planned(Server $server): string
    {
        if (! Allowed::open($server)) {
            return '';
        }

        return match (true) {
            ! Allowed::limit($server, 'work', true) => 'look',
            ! Allowed::limit($server, 'everything', true) => 'work',
            default => 'everything',
        };
    }

    /** @param array<string, string|int> $values */
    public static function say(string $key, array $values = []): string
    {
        return (string) trans("ext-aiaccess::server.$key", $values);
    }

    /** Reads the settings anew: a switch can be turned while a step runs. */
    public static function anew(): void
    {
        Extensions::settings('aiaccess')->all();
    }
}
