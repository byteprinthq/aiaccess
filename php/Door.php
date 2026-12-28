<?php

declare(strict_types=1);

namespace AiAccess;

use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Schedule;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/**
 * The one door. Whatever a program changes, by a tool of ours, through another extension or by taking something back, is a request to the panel,
 * and every such request is decided here on exactly what is about to be sent. No tool decides anything itself.
 *
 * What is not listed never goes out. What is listed and not known to be harmless waits for a press. What could open a shell is a kind of its own:
 * the lasting permission of a connection covers it only when the person ticked that as well.
 */
final class Door
{
    /** Files that are only read as settings or as words. Everything else could be run, or nobody knows. */
    private const string PLAIN = '~\.(?:ya?ml|json5?|properties|toml|conf|cfg|ini|txt|md|lang|csv|log)$~iD';

    /** Files a shell or Java takes its orders from, also when they look like words. */
    private const string ARGS = '~(?:^|/)(?:[\w.-]*args[\w.-]*|spigot\.yml)$~iD';

    /** Names of settings that say what the game shall start, such as "restart-script". With them any text becomes a script. */
    private const string STARTS = '~(?<![a-z])(?:scripts?|exec(?:ute|utable)?|shell|jvm|java)(?:[-_.]?(?:path|file|args?|opts|options|command|flags))?(?![a-z])~i';

    /** What a shell would read in a value as more than a word. */
    private const string SHELL = '~[$`;|&<>(){}"\'\\\\\r\n]~';

    /** Fields by which a person agrees to something. */
    private const string YES = '~^(?:agree|agreed|agreement|agreements|accept|accepted|terms|licen[cs]e|consent)$~iD';

    /** Addresses of other extensions that take a question by POST and only answer it. Looked up in their code; nobody else can put himself here. */
    private const string ASKS = '~^POST /extensions/(?:market|versions)/plan$~D';

    /** What the first tick covers of other extensions: ours, which take code only from catalogues they know. Behind any other address may be everything. */
    private const string OURS = '~^(?:POST /extensions/(?:market/(?:install|remove)|versions/changes|worlds/(?:create|switch)|players/do|logs/repairs|backups-plus(?:/\d+/restore)?)|PUT /extensions/config/file)$~D';

    /** Rights with which a guest can look and start, but change nothing on the server. With any other one they could do what the second tick is about. */
    private const array QUIET = ['websocket.connect', 'control.start', 'control.stop', 'control.restart', 'activity.read', 'allocation.read', 'backup.read', 'database.read', 'file.read', 'schedule.read', 'startup.read', 'user.read'];

    /** Changes of the panel. Its settings, keys, extensions and this extension are not among them, so they never happen. */
    private const array PANEL = [
        'POST' => '~^/(?:servers(?:/[\w-]+/suspension)?|users|nodes/\d+/allocations|eggs/catalog/import)$~D',
        'PUT' => '~^/(?:servers/[\w-]+/(?:details|build|startup)|users/\d+|nodes/\d+|eggs/\d+)$~D',
        'DELETE' => '~^/(?:servers/[\w-]+|users/\d+|nodes/\d+(?:/allocations/\d+)?|eggs/\d+)$~D',
    ];

    /**
     * @param  array<string, mixed>|string|null  $body
     * @param  array<string, mixed>  $query
     */
    public static function decide(Inside $inside, string $method, string $path, array|string|null $body, array $query): Verdict
    {
        if (preg_match('~^/api/client/servers/([0-9a-f-]{36})(/.*)$~D', $path, $found) === 1) {
            $server = Server::query()->where('uuid', $found[1])->first();

            return $server === null ? Verdict::NeverHere : self::server($inside, $server, $method, $found[2], $body, $query);
        }
        if (preg_match('~^/api/admin(/.*)$~D', $path, $found) === 1 && preg_match(self::PANEL[$method] ?? '~^$~D', $found[1]) === 1) {
            return self::panel($inside, $method, $found[1], (array) $body);
        }

        return Verdict::NeverHere;
    }

    /** @param array<string, mixed>|string|null $body */
    private static function server(Inside $inside, Server $server, string $method, string $path, array|string|null $body, array $query): Verdict
    {
        if (preg_match('~^/extensions/([a-z][a-z0-9-]*)(?:/|$)~D', $path, $found) === 1) {
            // What it does behind its address is not to be seen from here.
            return match (true) {
                $found[1] === 'aiaccess' => Verdict::NeverHere,
                self::agrees((array) $body) => Verdict::NeverAgreement,
                preg_match(self::ASKS, "$method $path") === 1 => Verdict::Go,
                preg_match(self::OURS, "$method $path") !== 1, self::starts((array) $body), self::runs((string) ($body['path'] ?? 'x.txt')) => Verdict::Shell,
                default => Verdict::Press,
            };
        }
        if ($path !== '/files/write' && $path !== '/files/delete' && self::agrees((array) $body)) {
            return Verdict::NeverAgreement;
        }

        return match (1) {
            preg_match('~^POST /files/write$~D', "$method $path") => self::write($inside, $server, (string) ($query['file'] ?? ''), (string) $body),
            preg_match('~^PUT /files/rename$~D', "$method $path") => Verdict::worst(...array_map(fn (array $one): Verdict => match (true) {
                self::runs((string) $one['to']) => Verdict::Shell,
                // What is harmless in one place may be read as an order in another.
                default => Verdict::Press,
            }, array_values((array) ($body['files'] ?? [])))),
            preg_match('~^POST /power$~D', "$method $path") => self::press(! in_array($body['signal'] ?? '', ['start', 'stop', 'restart'], true)),
            preg_match('~^POST /command$~D', "$method $path") => self::command($server, (string) ($body['command'] ?? '')),
            preg_match('~^POST /schedules/\d+/tasks$~D', "$method $path") => self::task($server, (string) ($body['action'] ?? ''), (string) ($body['payload'] ?? '')),
            // Running it, or changing when it runs, is running what is in it, whoever put it there.
            preg_match('~^POST /schedules/(\d+)(?:/execute)?$~D', "$method $path", $found) => Verdict::worst(...array_map(fn ($one): Verdict => self::task($server, (string) $one->action, (string) $one->payload), array_values(Schedule::query()->with('tasks')->where('server_id', $server->id)->find($found[1])?->tasks->all() ?? []))),
            preg_match('~^PUT /startup/variable$~D', "$method $path") => self::variable($server, (string) ($body['key'] ?? ''), (string) ($body['value'] ?? '')),
            // A new name, folder, copy, archive, backup, database or empty schedule takes nothing away and runs nothing.
            preg_match('~^(?:POST /(?:files/(?:create-folder|copy|compress)|settings/rename|schedules|backups(?:/[0-9a-f-]{36}/lock)?|databases)|PUT /settings/docker-image)$~D', "$method $path") => Verdict::Go,
            preg_match('~^POST /settings/reinstall$~D', "$method $path") => self::installer($server->egg_id) ? Verdict::NeverAgreement : Verdict::Press,
            // Whoever comes in with more than looking can open the shell for the program.
            preg_match('~^POST /users(?:/[0-9a-f-]{36})?$~D', "$method $path") => array_diff((array) ($body['permissions'] ?? []), self::QUIET) === [] ? Verdict::Press : Verdict::Shell,
            // Nobody can look into an archive, and what comes out may be run.
            preg_match('~^POST /files/decompress$~D', "$method $path") => Verdict::Shell,
            preg_match('~^(?:POST /(?:files/delete|backups/[0-9a-f-]{36}/restore)|DELETE /(?:schedules/\d+|backups/[0-9a-f-]{36}|databases/\w+|users/[0-9a-f-]{36}))$~D', "$method $path") => Verdict::Press,
            default => Verdict::NeverHere,
        };
    }

    /** @param array<string, mixed> $body */
    private static function panel(Inside $inside, string $method, string $path, array $body): Verdict
    {
        if (str_starts_with($path, '/users')) {
            $known = preg_match('~^/users/(\d+)$~D', $path, $found) === 1 ? User::query()->find($found[1]) : null;
            // Whoever gets the mail of an account can set its password.
            $power = ($known !== null && $method === 'PUT' && ($body['email'] ?? null) !== $known->email) || filter_var($body['root_admin'] ?? false, FILTER_VALIDATE_BOOL) || ($body['password'] ?? null) !== null || $known?->root_admin;

            return $power ? Verdict::NeverPower : Verdict::Press;
        }
        $new = [];
        // A game from the catalogue of the panel brings a script that nobody here has read.
        $shell = $path === '/eggs/catalog/import';
        if (preg_match('~^/servers/([\w-]+)/details$~D', $path, $found) === 1) {
            // An owner may do everything on a server.
            $shell = (int) ($body['owner_id'] ?? 0) !== Server::query()->where('uuid', $found[1])->first()?->owner_id;
        }
        if ($path === '/servers') {
            // What the egg brings along by itself counts like something that was asked for.
            foreach (Egg::query()->with('variables')->find($body['egg_id'] ?? 0)->variables ?? [] as $one) {
                $new[$one->env_variable] = (string) $one->default_value;
            }
            if (self::installer((int) ($body['egg_id'] ?? 0))) {
                return Verdict::NeverAgreement;
            }
            $shell = ! self::begins($body, (string) ($body['startup'] ?? ''), array_map(strval(...), array_replace($new, (array) ($body['environment'] ?? [])))) || ! array_all(array_diff_assoc(array_map(strval(...), (array) ($body['environment'] ?? [])), $new), self::word(...)) || (int) ($body['owner_id'] ?? 0) !== $inside->user()->id;
        } elseif (preg_match('~^/servers/([\w-]+)/startup$~D', $path, $found) === 1) {
            $server = Server::query()->where('uuid', $found[1])->first();
            foreach (Egg::query()->with('variables')->find($body['egg_id'] ?? 0)->variables ?? [] as $one) {
                $new[$one->env_variable] = (string) $one->default_value;
            }
            // What a person set already stays as it is.
            $now = $server === null ? [] : Console::values($server);
            $shell = ! self::begins($body, (string) ($body['startup'] ?? $server?->startup), array_map(strval(...), array_replace($new, $now, (array) ($body['environment'] ?? []))));
            $body['environment'] = array_diff_assoc(array_map(strval(...), array_replace($new, $now, (array) ($body['environment'] ?? []))), $now);
            $shell = $shell || ! array_all($body['environment'], self::word(...));
            $new = [];
            if ($server !== null && ($body['startup'] ?? null) === $server->startup) {
                unset($body['startup']);
            }
        } elseif ($method === 'PUT' && preg_match('~^/eggs/(\d+)$~D', $path, $found) === 1) {
            $egg = Egg::query()->with('variables')->find($found[1]);
            $same = ($body['startup'] ?? null) === $egg?->startup;
            // An image can run anything by itself.
            $images = array_map(fn (string $one): string => trim(substr($one, (int) strpos("|$one", '|', 1))), explode("\n", (string) ($body['docker_images'] ?? '')));
            $shell = array_diff($images, array_values((array) $egg?->docker_images)) !== []
                || (! $same && ! Console::game((string) ($body['startup'] ?? ''), $egg?->variables->mapWithKeys(fn ($one): array => [$one->env_variable => (string) $one->default_value])->all() ?? []));
            if ($same) {
                unset($body['startup']);
            }
        }
        $startup = str_replace(['"', "'", '\\', '^', '`'], '', (string) preg_replace('~\{\{\s*[\w.]+\s*\}\}(?![\w=.])~', ' ', (string) ($body['startup'] ?? '')));

        return self::agrees(['environment' => array_replace($new, (array) ($body['environment'] ?? []))] + $body) || stripos($startup, 'eula') !== false ? Verdict::NeverAgreement : ($shell ? Verdict::Shell : Verdict::Press);
    }

    private static function press(bool $yes): Verdict
    {
        return $yes ? Verdict::Press : Verdict::Go;
    }

    /** Whether a file could be run, or nobody knows. */
    private static function runs(string $path): bool
    {
        return preg_match(self::PLAIN, $path) !== 1 || preg_match(self::ARGS, $path) === 1;
    }

    /**
     * Whether another extension is told what the game shall start.
     *
     * @param  array<array-key, mixed>  $body
     */
    private static function starts(array $body): bool
    {
        return array_any($body, fn (mixed $value, int|string $name): bool => is_array($value) ? self::starts($value) : preg_match(self::STARTS, $name === 'key' ? (string) $value : (string) $name) === 1);
    }

    /**
     * Whether what is set here surely starts a known game, in an image the game offers.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $values
     */
    private static function begins(array $body, string $startup, array $values): bool
    {
        $egg = Egg::query()->find($body['egg_id'] ?? 0);

        return $egg !== null && Console::game($startup, $values) && in_array(ltrim((string) ($body['docker_image'] ?? ''), '~'), array_map(fn (string $one): string => ltrim($one, '~'), array_values((array) $egg->docker_images)), true)
            && ! array_any($values, fn (string $one): bool => preg_match(self::SHELL, $one) === 1);
    }

    private static function write(Inside $inside, Server $server, string $path, string $new): Verdict
    {
        if (self::isLicence($path)) {
            return self::isNo($new) ? Verdict::Go : Verdict::NeverAgreement;
        }
        try {
            $old = $inside->text($server, '/files/contents', ['file' => $path]);
        } catch (No) {
            $old = '';
        }
        $before = explode("\n", $old);
        $fresh = array_values(array_filter(explode("\n", $new), fn (string $line): bool => ! in_array($line, $before, true)));
        if (self::says(implode("\n", $fresh))) {
            return Verdict::NeverAgreement;
        }

        return match (true) {
            Harmless::file($path, $old, $new) => Verdict::Go,
            self::runs($path), preg_match(self::STARTS, (string) preg_replace('~^\s*#.*$~m', '', implode("\n", $fresh))) === 1 => Verdict::Shell,
            default => Verdict::Press,
        };
    }

    private static function command(Server $server, string $command): Verdict
    {
        return Console::known($server) ? self::press(! Harmless::command($command)) : Verdict::Shell;
    }

    private static function task(Server $server, string $action, string $payload): Verdict
    {
        return match ($action) {
            'command' => self::command($server, $payload),
            'power' => self::press(! in_array($payload, ['start', 'stop', 'restart'], true)),
            'backup' => Verdict::Go,
            default => Verdict::Press,
        };
    }

    /** Harmless when it is one of a few we know. A plain word waits; anything else could be an address to load from or one more option for the start. */
    private static function variable(Server $server, string $name, string $value): Verdict
    {
        $now = Console::values($server);

        return match (true) {
            ! self::word($value) || ! Console::game((string) $server->startup, $now) || ! Console::game((string) $server->startup, array_replace($now, [$name => $value])) => Verdict::Shell,
            default => self::press(! Harmless::variable($name, $value)),
        };
    }

    private static function word(string $value): bool
    {
        return preg_match('~^(?:\w[\w.-]*)?$~D', $value) === 1;
    }

    /** An installation that touches the agreement may accept it, and nobody would have been asked. */
    private static function installer(int $egg): bool
    {
        return stripos((string) Egg::query()->find($egg)?->script_install, 'eula') !== false;
    }

    public static function isLicence(string $path): bool
    {
        return strcasecmp(trim(basename(str_replace('\\', '/', $path)), " \t."), 'eula.txt') === 0;
    }

    /** The file of the agreement is only comments and a plain no. How Java reads anything else is never a question then. */
    public static function isNo(string $text): bool
    {
        return array_all(preg_split('~\r\n|\n|\r~', $text) ?: [''], fn (string $line): bool => preg_match('~^(?:[ \t]*|#.*|eula=false[ \t]*)$~Ds', $line) === 1);
    }

    /**
     * Whether something in it accepts an agreement: by its name, by what it says, or because it becomes that file.
     *
     * @param  array<array-key, mixed>  $body
     */
    private static function agrees(array $body): bool
    {
        $yes = fn (string $name, mixed $value): bool => stripos($name, 'eula') !== false && ! in_array(strtolower(trim(is_bool($value) ? ($value ? '1' : '0') : (string) $value)), ['false', 'no', '0', 'off', ''], true);
        if (is_scalar($body['key'] ?? null) && is_scalar($body['value'] ?? null) && $yes((string) $body['key'], $body['value'])) {
            return true;
        }

        return array_any($body, fn (mixed $value, int|string $name): bool => match (true) {
            is_array($value) => self::agrees($value) || ($value !== [] && preg_match(self::YES, (string) $name) === 1),
            is_scalar($value) => $yes((string) $name, $value) || (preg_match(self::YES, (string) $name) === 1 && filter_var($value, FILTER_VALIDATE_BOOL)) || (is_string($value) && ($name !== 'from' && self::isLicence($value) || self::says($value))),
            default => false,
        });
    }

    private static function says(string $text): bool
    {
        return preg_match('~eula(?:\.agree)?\s*[:=]\s*(?:true|yes|on|1)\b~i', str_replace(['"', "'", '\\', '^', '`'], '', $text)) === 1;
    }
}
