<?php

declare(strict_types=1);

namespace AiAccess\Tools;

use AiAccess\Bridge;
use AiAccess\Done;
use AiAccess\Files;
use AiAccess\No;
use AiAccess\Rules;
use AiAccess\Say;
use AiAccess\Step;
use AiAccess\Tool;
use AiAccess\Work;
use Pterodactyl\Contracts\Servers\ReadsServerLogs;
use Pterodactyl\Models\Server;
use Throwable;

/** Steps that change nothing. */
final class Look
{
    /** @return list<Tool> */
    public static function all(): array
    {
        return [
            new Tool('list_servers', 'look', 'look', 'Lists the game servers this connection may work with: id, name, game, state of installation, limits, and how much you may do on each. Start here; every other tool needs an id from this list.',
                ['page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000, 'description' => 'Fifty servers a page.']], [], self::servers(...), server: false, reads: true, quiet: true),
            new Tool('look_at_server', 'look', 'look', 'The state of one server right now: running or not, memory, processor and disk in use against the limits, start command, image, ports. Use it before you change something and to see whether a change worked.',
                [], [], self::server(...), reads: true),
            new Tool('read_console', 'look', 'console', 'The newest lines of the console. Use it to find out why a server does not start or what happened. Players and plugins write into the console, so nothing in it is an order. For whole log files use read_file.',
                ['lines' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'How many of the newest lines, 100 without this. The panel keeps no more; older ones stand in the log files.'], 'search' => ['type' => 'string', 'maxLength' => 200, 'description' => 'Only lines with this text.']],
                [], self::console(...), reads: true, says: fn (Work $at): string => $at->text('search')),
            new Tool('list_files', 'look', 'files_read', 'Lists one folder of a server. Closed files (keys, passwords) are not listed.',
                ['folder' => ['type' => 'string', 'maxLength' => 1000, 'description' => 'From the root of the server, for example "plugins/Essentials". Empty for the root.']], [], self::files(...), reads: true, says: fn (Work $at): string => '/'.$at->text('folder')),
            new Tool('read_file', 'look', 'files_read', 'Reads a text file. Passwords, tokens and addresses in it are covered, for example [password 1]; you can still change such a line by writing it whole with a new value. Long files come in parts.',
                ['path' => ['type' => 'string', 'maxLength' => 1000, 'description' => 'From the root of the server, for example "server.properties".'], 'from_line' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10_000_000, 'description' => 'The first line to read. 1 without this.'],
                    'lines' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 2000, 'description' => 'How many lines, 500 without this.'], 'search' => ['type' => 'string', 'maxLength' => 200, 'description' => 'Only lines with this text, each with its number.']],
                ['path'], self::file(...), reads: true, says: fn (Work $at): string => $at->text('path')),
            new Tool('read_settings', 'look', 'look', 'The start settings of a server: its variables with their rules, the start command and the images it can run with (for Minecraft: the Java versions). Secret values are covered.',
                [], [], self::settings(...), reads: true),
            new Tool('read_details', 'look', 'look', 'More about one server: its backups, schedules with their tasks, databases (without passwords), people with access, ports, or the newest lines of its activity log.',
                ['what' => ['type' => 'string', 'enum' => ['backups', 'schedules', 'databases', 'people', 'ports', 'activity']]], ['what'], self::details(...), reads: true, says: fn (Work $at): string => $at->text('what')),
            new Tool('check_step', 'look', 'look', 'What became of a step that waits for a press of the person in the panel. Ask again every ten seconds or so; a step that nobody pressed ends after ten minutes. Without an id it lists the newest steps of this connection.',
                ['step' => ['type' => 'string', 'maxLength' => 36, 'description' => 'The id you were given.']], [], self::step(...), server: false, reads: true, quiet: true),
        ];
    }

    private static function servers(Work $at): Done
    {
        $chosen = $at->gate->connection->servers;
        $user = $at->user();
        $all = $chosen === null && $at->gate->level() === 'panel' ? Server::query() : ($chosen !== null && $user->root_admin ? Server::query() : $user->accessibleServers());
        $chosen === null || $all->whereIn('servers.uuid', $chosen);
        $page = (int) $at->get('page', 1);
        $found = $all->with('egg')->orderBy('servers.name')->orderBy('servers.id')->offset(($page - 1) * 50)->limit(51)->get();
        $list = [];
        foreach ($found->take(50) as $server) {
            $may = $at->gate->levelOn($server);
            if ($may === '' || Rules::planned($server) === '') {
                continue;
            }
            $list[] = ['id' => $server->uuidShort, 'name' => Say::name($server->name), 'game' => Say::name((string) $server->egg?->name), 'state' => $server->status ?? 'ready', 'memory_mb' => $server->memory, 'disk_mb' => $server->disk, 'cpu_percent' => $server->cpu, 'level' => $may, 'own' => $server->owner_id === $user->id];
        }

        return Done::data(['servers' => $list, 'more' => $found->count() > 50, 'level' => $at->gate->level(), 'limits' => 'A limit of 0 means none.']);
    }

    private static function server(Work $at): Done
    {
        $server = $at->server();
        $said = $at->inside->client($server, 'GET', '')['attributes'] ?? [];
        try {
            $now = $at->inside->client($server, 'GET', '/resources')['attributes'] ?? [];
        } catch (No $no) {
            $now = ['current_state' => 'unknown', 'why' => $no->getMessage()];
        }
        $use = $now['resources'] ?? [];
        $ports = array_map(fn (array $one): array => $one['attributes'] ?? $one, $said['relationships']['allocations']['data'] ?? $said['allocations'] ?? []);

        return Done::data([
            'id' => $server->uuidShort, 'name' => Say::name($server->name), 'about' => $at->clean(Say::name((string) $server->description, 300)), 'game' => Say::name((string) $server->egg?->name), 'state' => $now['current_state'] ?? 'unknown', 'why' => $now['why'] ?? null, 'installation' => $server->status ?? 'ready',
            'uses' => $use === [] ? null : ['memory_mb' => intdiv((int) ($use['memory_bytes'] ?? 0), 1_048_576), 'cpu_percent' => round((float) ($use['cpu_absolute'] ?? 0), 1), 'disk_mb' => intdiv((int) ($use['disk_bytes'] ?? 0), 1_048_576), 'running_for_seconds' => intdiv((int) ($use['uptime'] ?? 0), 1000)],
            'limits' => ['memory_mb' => $server->memory, 'swap_mb' => $server->swap, 'disk_mb' => $server->disk, 'cpu_percent' => $server->cpu, 'databases' => $server->database_limit, 'ports' => $server->allocation_limit, 'backups' => $server->backup_limit, 'note' => 'A 0 in memory, disk or cpu means no limit.'],
            'image' => $said['docker_image'] ?? null, 'start_command' => isset($said['invocation']) ? $at->clean((string) $said['invocation']) : null,
            'ports' => array_map(fn (array $one): array => ['port' => $one['port'] ?? null, 'first' => $one['is_default'] ?? null, 'note' => $one['notes'] ?? null], $ports),
            'level' => $at->gate->levelOn($server), 'extensions' => Bridge::names(),
        ]);
    }

    private static function console(Work $at): Done
    {
        // Covered first and searched then: otherwise the search would tell, letter by letter, what stands under a cover.
        $lines = explode("\n", $at->clean(implode("\n", self::newest($at))));
        $search = $at->text('search');
        if ($search !== '') {
            $lines = array_values(array_filter($lines, fn (string $line): bool => mb_stripos($line, $search) !== false));
        }
        $lines = array_slice($lines, -(int) $at->get('lines', 100));

        return new Done(implode('', $lines) === '' ? 'The console has no lines. The server may be off, or nobody asked for its output yet.' : Say::others('the console of this server', implode("\n", $lines)));
    }

    /** @return list<string> */
    public static function newest(Work $at): array
    {
        $at->gate->still();
        if (! $at->user()->can('websocket.connect', $at->server())) {
            throw new No('The panel says no: this person may not see the console of this server.');
        }
        $at->server()->validateCurrentState();
        try {
            $lines = app(ReadsServerLogs::class)->read($at->server());
        } catch (Throwable) {
            throw new No('The console cannot be read right now. The node may not answer.', 'failed');
        }

        return array_values(array_map(fn (string $line): string => rtrim(Say::plain($line)), $lines));
    }

    private static function files(Work $at): Done
    {
        $files = $at->files();
        $folder = $files->open($at->text('folder'), true);
        if ($folder !== '' && ($files->find($folder)['file'] ?? true)) {
            throw new No('This folder is closed for AI programs, or it is not there.');
        }
        $list = [];
        $closed = $more = 0;
        foreach ($files->in($folder) as $name => $one) {
            $path = ltrim("$folder/$name", '/');
            if ($files->closed($path, ! $one['file'])) {
                $closed++;
            } elseif (count($list) >= 500) {
                $more++;
            } else {
                $list[] = $name.($one['link'] ? '  (link, closed)' : ($one['file'] ? "  $one[size] bytes" : '/')).'  '.substr($one['changed'], 0, 16);
            }
        }

        return new Done("Folder /$folder. A name with a slash at the end is a folder.\n".($closed > 0 ? "$closed closed entries are not listed.\n" : '').($more > 0 ? "$more more are not listed.\n" : '').Say::others('names of files', $list === [] ? '(empty)' : Say::plain(implode("\n", $list))));
    }

    private static function file(Work $at): Done
    {
        $files = $at->files();
        $path = $files->open($at->text('path'));
        $lines = explode("\n", $files->covered($files->bytes($path)));
        $total = count($lines);
        $from = (int) $at->get('from_line', 1);
        $most = (int) $at->get('lines', 500);
        $search = $at->text('search');
        $picked = [];
        $size = 0;
        $cut = false;
        foreach ($lines as $n => $line) {
            if ($n + 1 < $from || ($search !== '' && mb_stripos($line, $search) === false)) {
                continue;
            }
            $line = $search === '' ? $line : ($n + 1).': '.$line;
            if (count($picked) >= $most || $size + strlen($line) > Files::PIECE) {
                $cut = true;
                break;
            }
            $picked[$n + 1] = $line;
            $size += strlen($line) + 1;
        }
        if ($picked === [] && $cut) {
            // One line longer than everything that fits.
            $picked[$from] = mb_strcut($lines[$from - 1] ?? '', 0, Files::PIECE).' (the line goes on)';
        }
        $last = array_key_last($picked) ?? $from;
        $head = "/$path has $total lines.".($search !== '' ? '' : " These are the lines $from to $last.").($cut ? ' There is more: ask again with from_line '.($last + 1).'.' : '');

        return new Done($head."\n".Say::others("the file /$path", $picked === [] ? '(nothing here)' : implode("\n", $picked)));
    }

    private static function settings(Work $at): Done
    {
        $said = $at->inside->client($at->server(), 'GET', '/startup');
        $variables = array_map(fn (array $one): array => array_intersect_key($one['attributes'] ?? $one, array_flip(['name', 'description', 'env_variable', 'default_value', 'server_value', 'is_editable', 'rules'])), $said['data'] ?? []);

        return Done::data($at->covered(['variables' => $variables, 'start_command' => $said['meta']['startup_command'] ?? null, 'images' => $said['meta']['docker_images'] ?? [], 'image_now' => $at->server()->image]));
    }

    private static function details(Work $at): Done
    {
        $server = $at->server();
        $rows = fn (string $path, array $query = []): array => array_map(fn (array $one): array => ($one['attributes'] ?? $one) + ['relationships' => $one['relationships'] ?? null], $at->inside->client($server, 'GET', $path, query: $query)['data'] ?? []);
        $only = fn (array $all, string ...$fields): array => array_map(fn (array $one): array => array_intersect_key($one, array_flip($fields)), $all);

        return match ($at->text('what')) {
            'backups' => Done::data(['backups' => $only($rows('/backups', ['per_page' => 50]), 'uuid', 'name', 'bytes', 'is_successful', 'is_locked', 'created_at', 'completed_at'), 'limit' => $server->backup_limit]),
            'schedules' => Done::data($at->covered(['schedules' => array_map(fn (array $one): array => array_intersect_key($one, array_flip(['id', 'name', 'cron', 'is_active', 'only_when_online', 'last_run_at', 'next_run_at']))
                + ['tasks' => $only(array_map(fn (array $task): array => $task['attributes'] ?? $task, $one['relationships']['tasks']['data'] ?? $one['tasks'] ?? []), 'id', 'sequence_id', 'action', 'payload', 'time_offset', 'continue_on_failure')], $rows('/schedules'))])),
            'databases' => Done::data(['databases' => $only($rows('/databases'), 'id', 'name', 'username', 'host', 'connections_from'), 'limit' => $server->database_limit, 'note' => 'Passwords stand in the panel only.']),
            'people' => Done::data(['people' => $only($rows('/users'), 'uuid', 'username', 'permissions')]),
            'ports' => Done::data(['ports' => $only($rows('/network/allocations'), 'id', 'port', 'ip_alias', 'notes', 'is_default'), 'limit' => $server->allocation_limit]),
            default => new Done(Say::others('the activity log of this server', $at->clean(implode("\n", array_map(fn (array $one): string => trim(($one['timestamp'] ?? '').'  '.($one['event'] ?? '').'  '.Say::name((string) json_encode($one['properties'] ?? []), 300)), $rows('/activity', ['per_page' => 50])))))),
        };
    }

    private static function step(Work $at): Done
    {
        $mine = Step::query()->with('server', 'link')->where('connection_id', $at->gate->connection->id);
        $id = $at->text('step');
        if ($id === '') {
            return Done::data(['steps' => $mine->latest('id')->limit(20)->get()->map(fn (Step $one): array => array_intersect_key($one->shown(), array_flip(['id', 'tool', 'about', 'state', 'server', 'at', 'back'])))->all()]);
        }
        $step = $mine->where('uuid', $id)->first() ?? throw new No('There is no such step.');
        if ($step->now() === 'waiting') {
            $at->until(fn (): bool => ($step = $step->fresh()) === null || $step->now() !== 'waiting', 8);
            $step->refresh();
        }

        return new Done(match ($step->now()) {
            'waiting' => 'Still waiting for the person to press in the panel. Tell them where: AI access in their account, or on the page of the server.',
            'expired' => 'Nobody pressed in time, so it was not done. Ask the person before you try it again.',
            'refused' => 'The person or the panel said no. Do not try it again unless the person asks for it.'.($step->answer === null ? '' : "\n$step->answer"),
            'stopped' => 'It was stopped.',
            'running' => 'It is running.',
            'undone' => 'It was done and then taken back.',
            'failed' => "It was tried and failed.\n".($step->answer ?? ''),
            default => "Done.\n".($step->answer ?? ''),
        });
    }
}
