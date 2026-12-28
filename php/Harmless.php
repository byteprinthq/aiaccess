<?php

declare(strict_types=1);

namespace AiAccess;

/**
 * The short lists of what happens without a press although it changes something: a few commands that every game reads the same way, and a few
 * settings that give nobody anything. What is not in here waits. Nothing in here looks for bad words: there is always one more way to write them.
 */
final class Harmless
{
    /**
     * Whole commands. Asking a game something, or talking to its players. Not in here: stopping (that is a step of its own, with a right and a
     * switch of its own), and whatever is about one player.
     */
    private const string COMMANDS = '~^/?(?:list|glist|tps|mspt|version|ver|about|plugins|pl|seed|status|stats|players|playing|playerlist|fps|uptime|save-all|save-all flush|save-on|whitelist list|banlist|banlist players|(?:help|\?)(?: [\w-]{1,40})?|time query (?:day|daytime|gametime)|time set (?:day|night|noon|midnight|\d{1,8})|weather (?:clear|rain|thunder)(?: \d{1,7})?|say [^;|&`$\\\\\p{C}]+)$~Du';

    /** Settings of a Minecraft server that change how it plays or how fast it is, and nothing about who may do what or who gets in. */
    private const array SETTINGS = [
        'motd', 'max-players', 'difficulty', 'pvp', 'view-distance', 'simulation-distance', 'spawn-monsters', 'spawn-animals', 'spawn-npcs', 'allow-nether', 'allow-flight', 'player-idle-timeout', 'max-tick-time', 'network-compression-threshold',
        'entity-broadcast-range-percentage', 'sync-chunk-writes', 'use-native-transport', 'pause-when-empty-seconds', 'region-file-compression', 'max-chained-neighbor-updates', 'hide-online-players',
        'server-name', 'tick-distance', 'max-threads',
    ];

    /** Start values with one plain word in them that only count for the version of a game or its size. */
    private const array VARIABLES = ['MINECRAFT_VERSION', 'MC_VERSION', 'VANILLA_VERSION', 'BEDROCK_VERSION', 'BUILD_NUMBER', 'BUILD_TYPE', 'FORGE_VERSION', 'FABRIC_VERSION', 'LOADER_VERSION', 'NEOFORGE_VERSION', 'MAX_PLAYERS', 'MAXPLAYERS', 'VIEW_DISTANCE'];

    public static function command(string $line): bool
    {
        return preg_match(self::COMMANDS, $line) === 1;
    }

    public static function variable(string $name, string $value): bool
    {
        return in_array($name, self::VARIABLES, true) && preg_match('~^(?:\w[\w.]*(?:-[\w.]+)*)?$~D', $value) === 1;
    }

    /** Whether a file may get this text. Everything a plugin reads can hold commands for the console, so it is only notes and one file we know. */
    public static function file(string $path, string $old, string $new): bool
    {
        $name = Path::name($path);
        if (preg_match('~\.md$~iD', $name) === 1) {
            return true;
        }
        if ($name !== 'server.properties') {
            return false;
        }
        [$before, $after] = [self::properties($old), self::properties($new)];
        if ($before === null || $after === null) {
            return false;
        }
        // Also what is not there any more: without its line a setting goes back to what the game thinks best.
        $changed = array_keys(array_diff_assoc($before, $after) + array_diff_assoc($after, $before));

        return array_diff($changed, self::SETTINGS) === [];
    }

    /**
     * The settings in such a file, or null when one line of it is not written in the plain way "name=value". Java reads many others ("a b", "a:b",
     * "\u0061=b", a value over two lines); they are not explained here, they wait.
     *
     * @return array<string, string>|null
     */
    private static function properties(string $text): ?array
    {
        $all = [];
        foreach (preg_split('~\r\n|\n|\r~', $text) ?: [] as $line) {
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            if (preg_match('~^([A-Za-z][\w.-]*)=(.*)$~Ds', $line, $found) !== 1 || str_ends_with($line, '\\')) {
                return null;
            }
            // The same setting twice: which of the two counts is for the game to say, so it waits.
            if (isset($all[$found[1]])) {
                return null;
            }
            $all[$found[1]] = $found[2];
        }

        return $all;
    }
}
