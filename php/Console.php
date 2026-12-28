<?php

declare(strict_types=1);

namespace AiAccess;

use Illuminate\Support\Facades\Date;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\EggVariable;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\ServerVariable;
use Throwable;

/**
 * Whether the console of a server is known to be that of a game. Behind anything else may stand a shell, where one line can do everything.
 * Nothing is remembered: it is decided by the start command, and only when that cannot have changed since the process began.
 */
final class Console
{
    /** Programs that only know the commands of their game. */
    private const string GAMES = '~^(?:\./)?(?:bedrock_server|srcds_run|srcds_linux|RustDedicated|TerrariaServer(?:\.bin\.x86_64)?|ts3server|mumble-server|factorio)$~D';

    /** The way the panel's own egg for Forge chooses between two files. */
    private const string FORGE = '~\$\(\s*\[\[\s*!\s*-f unix_args\.txt\s*\]\]\s*&&\s*printf %s "(-jar [\w./-]+)"\s*\|\|\s*printf %s "@unix_args\.txt"\s*\)~';

    /** A node fetches the start command a few seconds before the process begins. */
    private const int CLOSE = 10;

    public static function known(Server $server): bool
    {
        if (! self::game((string) $server->startup, self::values($server))) {
            return false;
        }
        try {
            $said = Daemon::server($server)->details();
        } catch (Throwable) {
            return false;
        }
        if (($said['state'] ?? '') === 'offline') {
            return true;
        }
        $runs = (int) ($said['utilization']['uptime'] ?? 0);

        // Without a time nobody can say what was started.
        return ($said['state'] ?? '') === 'running' && $runs > 0 && self::touched($server) < time() - intdiv($runs, 1000) - self::CLOSE;
    }

    /** @param array<string, string> $values */
    public static function game(string $startup, array $values): bool
    {
        $line = (string) preg_replace_callback('~\{\{\s*(?:server\.build\.env\.|env\.)?(\w+)\s*\}\}~', fn (array $found): string => match ($found[1]) {
            'SERVER_MEMORY', 'SERVER_PORT' => '1',
            'SERVER_IP' => '0.0.0.0',
            default => $values[$found[1]] ?? '`',
        }, $startup);
        $line = str_replace(['\\"', '"', "'"], '', (string) preg_replace(self::FORGE, '$1', $line));
        if (preg_match('~[^\w\s./:=+,@%#!?-]~u', $line) === 1 || str_contains($line, "\n")) {
            return false;
        }
        $words = preg_split('~\s+~', trim($line)) ?: [];
        if ($words[0] !== 'java') {
            return preg_match(self::GAMES, $words[0]) === 1;
        }

        return preg_match('~ -jar [\w./+-]+\.jar(?: |$)| @(?:[\w./-]*/)?(?:unix|user_jvm)_args\.txt(?: |$)~', $line) === 1 && preg_match('~ (?:-javaagent|-agent|-XX:On|-XX:Flags|-cp|-classpath|--class-path|@(?!(?:[\w./-]*/)?(?:unix|user_jvm)_args\.txt))~i', $line) !== 1;
    }

    /** @return array<string, string> */
    public static function values(Server $server): array
    {
        return $server->variables()->get()->mapWithKeys(fn ($one): array => [$one->env_variable => (string) ($one->server_value ?? $one->default_value)])->all();
    }

    /** When something was last changed that makes the start command. */
    private static function touched(Server $server): int
    {
        $times = [$server->updated_at, ServerVariable::query()->where('server_id', $server->id)->max('updated_at'), Egg::query()->whereKey($server->egg_id)->value('updated_at'), EggVariable::query()->where('egg_id', $server->egg_id)->max('updated_at')];

        return max(array_map(fn (mixed $one): int => $one === null ? 0 : Date::parse($one)->getTimestamp(), $times));
    }
}
