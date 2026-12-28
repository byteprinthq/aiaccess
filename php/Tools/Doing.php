<?php

declare(strict_types=1);

namespace AiAccess\Tools;

use AiAccess\Cleaner;
use AiAccess\Done;
use AiAccess\Door;
use AiAccess\Facts;
use AiAccess\Files;
use AiAccess\No;
use AiAccess\Path;
use AiAccess\Say;
use AiAccess\Tool;
use AiAccess\Work;
use Pterodactyl\Contracts\Servers\ReadsServerState;
use Throwable;

/** Everyday work. What can be taken back keeps the way back. */
final class Doing
{
    private const array PATH = ['type' => 'string', 'maxLength' => 1000, 'description' => 'From the root of the server, for example "plugins/Essentials/config.yml".'];

    /** Commands that give somebody power, change the world for good or stop the game checking who somebody is. */
    private const array HEAVY = ['rights', 'world', 'check'];

    /** @return list<Tool> */
    public static function all(): array
    {
        return [
            new Tool('power', 'work', 'power', 'Starts, stops or restarts a server and waits up to 45 seconds until it is there. Players are thrown out when it stops, so ask the person first if somebody may be playing. "kill" cuts it off without saving and waits for a press of the person.',
                ['action' => ['type' => 'string', 'enum' => ['start', 'stop', 'restart', 'kill']]], ['action'], self::power(...), says: fn (Work $at): string => $at->text('action')),
            new Tool('send_command', 'work', 'commands', 'Types one command into the console of a running server and gives back what the console said right after it. Commands that only ask or talk (list, say, tps, save-all, time set day, weather clear) go at once, all others wait for a press of the person.',
                ['command' => ['type' => 'string', 'maxLength' => 500, 'description' => 'One line, as it is typed in the console, usually without a slash.'], 'wait' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 20, 'description' => 'Seconds to wait for lines, 3 without this.']],
                ['command'], self::command(...), says: fn (Work $at): string => $at->text('command')),
            new Tool('edit_file', 'work', 'files', 'Changes one place in a text file. The old text has to stand there exactly once, letter for letter as read_file showed it. The file before is kept and can be taken back. A few settings of server.properties (motd, max-players, view-distance and the like) change at once, everything else waits for a press of the person.',
                ['path' => self::PATH, 'old_text' => ['type' => 'string', 'maxLength' => 60_000], 'new_text' => ['type' => 'string', 'maxLength' => 60_000]], ['path', 'old_text', 'new_text'], self::edit(...),
                says: fn (Work $at): string => $at->text('path'), locks: true, mark: self::seen(...)),
            new Tool('write_file', 'work', 'files', 'Writes a whole text file: a new one, or a new text for one that is there. The file before is kept and can be taken back. For a small change use edit_file. The folder has to be there. Waits for a press like edit_file.',
                ['path' => self::PATH, 'text' => ['type' => 'string', 'maxLength' => Files::WHOLE]], ['path', 'text'], self::write(...), says: fn (Work $at): string => $at->text('path'), locks: true, mark: self::seen(...)),
            new Tool('manage_files', 'work', 'files', 'Orders files: makes a folder, copies a file, packs into an archive, renames or moves a single file (waits for a press), unpacks an archive (waits for a press). Renaming and moving can be taken back. Nothing is written over: a name that is taken is refused. Unpacking may write over files, so pack or back up first.',
                ['action' => ['type' => 'string', 'enum' => ['folder', 'move', 'copy', 'pack', 'unpack']], 'path' => self::PATH, 'to' => ['type' => 'string', 'maxLength' => 1000, 'description' => 'For move: the new path, from the root of the server.']],
                ['action', 'path'], self::order(...), says: fn (Work $at): string => $at->text('action').' '.$at->text('path').($at->text('to') === '' ? '' : ' > '.$at->text('to')), locks: true, mark: fn (Work $at): string => Files::mark($at->inside, $at->server(), $at->files()->open($at->text('path')))),
            new Tool('change_settings', 'work', 'settings', 'Changes start settings: one variable, the image (for Minecraft: the Java version), or the name of the server. What was set before can be taken back. Most settings only count after a restart.',
                ['variable' => ['type' => 'string', 'maxLength' => 191, 'description' => 'The env_variable from read_settings.'], 'value' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'The new value of the variable.'],
                    'image' => ['type' => 'string', 'maxLength' => 300, 'description' => 'One of the images from read_settings.'], 'name' => ['type' => 'string', 'maxLength' => 191]],
                [], self::settings(...), says: fn (Work $at): string => $at->text('variable').$at->text('image').$at->text('name'), locks: true),
            new Tool('change_schedule', 'work', 'schedules', 'Makes, changes, runs or deletes a schedule with its tasks. A change replaces the times; tasks given here are added in this order. Times are in the time zone of the panel.',
                ['action' => ['type' => 'string', 'enum' => ['make', 'change', 'run', 'delete']], 'schedule' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The id from read_details, for everything but make.'], 'name' => ['type' => 'string', 'maxLength' => 191],
                    'minute' => ['type' => 'string', 'maxLength' => 60], 'hour' => ['type' => 'string', 'maxLength' => 60], 'day_of_month' => ['type' => 'string', 'maxLength' => 60], 'month' => ['type' => 'string', 'maxLength' => 60], 'day_of_week' => ['type' => 'string', 'maxLength' => 60],
                    'active' => ['type' => 'boolean'], 'only_when_online' => ['type' => 'boolean'],
                    'tasks' => ['type' => 'array', 'maxItems' => 10, 'items' => ['type' => 'object', 'required' => ['action'], 'properties' => ['action' => ['type' => 'string', 'enum' => ['command', 'power', 'backup']], 'payload' => ['type' => 'string', 'maxLength' => 500, 'description' => 'The command; or start, stop, restart, kill; or files a backup leaves out.'], 'wait_seconds' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 900]]]]],
                ['action'], self::schedule(...), says: self::plan(...),
                // What a schedule runs is what a press on it means, so it has to be the same then.
                mark: fn (Work $at): string => (string) Facts::schedule($at->server(), (int) $at->get('schedule', 0))),
            new Tool('make_backup', 'work', 'backups', 'Makes a backup and waits a while for it. Do this before larger changes. The number of backups is limited; read_details shows how many there are.',
                ['name' => ['type' => 'string', 'maxLength' => 191], 'leave_out' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Files to leave out, one pattern a line.']], [], self::backup(...), says: fn (Work $at): string => $at->text('name')),
            new Tool('take_back', 'work', 'look', 'Takes back a step you did before: the file, setting or name is as it was. Waits for a press of the person, who can also take it back in the panel. It is refused when somebody changed the same thing since then.',
                ['step' => ['type' => 'string', 'maxLength' => 36, 'description' => 'The id of the step.']], ['step'], fn (Work $at): Done => throw new No('This is done by the runner.', 'failed'), server: false,
                says: fn (Work $at): string => Facts::of('take_back', ['step' => $at->text('step')], null, $at->gate->connection->id)['step'] ?? ''),
        ];
    }

    private static function state(Work $at): string
    {
        try {
            return app(ReadsServerState::class)->read($at->server())->state;
        } catch (Throwable) {
            return 'unknown';
        }
    }

    private static function power(Work $at): Done
    {
        $action = $at->text('action');
        $before = self::state($at);
        $at->inside->client($at->server(), 'POST', '/power', ['signal' => $action]);
        $wanted = in_array($action, ['start', 'restart'], true) ? 'running' : 'offline';
        $left = $action !== 'restart' || $before !== 'running';
        $begun = false;
        $there = $at->until(function () use ($at, $wanted, &$left, &$begun, &$state): bool {
            $state = self::state($at);
            $left = $left || $state !== 'running';
            $begun = $begun || $state === 'starting';

            // A start that falls back to "offline" has failed; waiting longer helps nobody.
            return ($left && $state === $wanted) || ($wanted === 'running' && $begun && $state === 'offline');
        }, 45);
        $text = $there && $state === $wanted ? "The server is $state now." : "The server is \"$state\" now, not \"$wanted\".".($state === 'starting' || $state === 'stopping' ? ' It may need longer; look again with look_at_server.' : '');
        if ($at->also('console', 'websocket.connect')) {
            $text .= "\n".Say::others('the newest lines of its console', $at->clean(implode("\n", array_slice(Look::newest($at), -25))));
        }

        return new Done($text);
    }

    private static function line(Work $at): string
    {
        $command = trim($at->text('command'));

        return $command === '' || preg_match('~[\p{C}\p{Zl}\p{Zp}]~u', $command) !== 0 ? throw new No('A command is one line, without signs that cannot be seen.') : $command;
    }

    private static function command(Work $at): Done
    {
        $command = self::line($at);
        $sees = $at->also('console', 'websocket.connect');
        $before = $sees ? Look::newest($at) : [];
        $at->inside->client($at->server(), 'POST', '/command', ['command' => $command]);
        if (! $sees) {
            return new Done('Sent. This connection may not see the console, so there is no answer to show.');
        }
        $new = [];
        $at->until(function () use ($at, $before, &$new): bool {
            $new = self::since($before, Look::newest($at));

            return false;
        }, (int) $at->get('wait', 3));

        return new Done("Sent.\n".($new === [] ? 'The console said nothing in this time.' : Say::others('what the console said after the command', $at->clean(implode("\n", $new)))));
    }

    /**
     * The lines that came after the ones that were there.
     *
     * @param  list<string>  $before
     * @param  list<string>  $now
     * @return list<string>
     */
    public static function since(array $before, array $now): array
    {
        if ($before === []) {
            return $now;
        }
        // The console keeps a hundred lines. The longest end of the old ones that is a beginning of the new ones is where the new begins.
        for ($keep = min(count($before), count($now)); $keep > 0; $keep--) {
            if (array_slice($before, -$keep) === array_slice($now, 0, $keep)) {
                return array_slice($now, $keep);
            }
        }

        return $now;
    }

    /** @return array{string, string, string} path, old bytes, new bytes */
    private static function edited(Work $at): array
    {
        $files = $at->files();
        $path = $files->open($at->text('path'));
        $old = $files->bytes($path, true);

        return [$path, $old, $files->part($at->text('old_text'), $at->text('new_text'), $old)];
    }

    /** The bytes a change was asked for. */
    private static function seen(Work $at): string
    {
        $path = $at->files()->open($at->text('path'));

        return $path."\0".($at->files()->find($path) === null ? 'new' : $at->files()->bytes($path, true));
    }


    private static function edit(Work $at): Done
    {
        [$path, $old, $new] = self::edited($at);
        if ($old === $new) {
            throw new No('Nothing would change.');
        }
        $back = $at->files()->write($path, $new, $old);

        return new Done("/$path is changed. The file before is kept.", $back);
    }

    /** @return array{string, string|null, string} */
    private static function written(Work $at): array
    {
        $files = $at->files();
        $path = $files->open($at->text('path'));
        $there = $files->find($path);
        if ($there !== null && ! $there['file']) {
            throw new No('There is a folder with this name.');
        }
        $folder = str_contains($path, '/') ? substr($path, 0, (int) strrpos($path, '/')) : '';
        if ($there === null && $folder !== '' && ($files->find($folder)['file'] ?? true)) {
            throw new No("The folder /$folder is not there. Make it first with manage_files.");
        }
        $old = $there === null ? null : $files->bytes($path, true);

        return [$path, $old, $files->whole($at->text('text'), $old)];
    }

    private static function write(Work $at): Done
    {
        [$path, $old, $new] = self::written($at);
        if ($old === $new) {
            throw new No('Nothing would change.');
        }
        $back = $at->files()->write($path, $new, $old);

        return new Done($old === null ? "/$path is written. It is new." : "/$path is written. The file before is kept.", $back);
    }

    private static function order(Work $at): Done
    {
        $files = $at->files();
        $server = $at->server();
        $action = $at->text('action');
        $path = $files->open($at->text('path'), $action === 'folder');
        $split = fn (string $path): array => str_contains($path, '/') ? [substr($path, 0, (int) strrpos($path, '/')), Path::name($path)] : ['', $path];
        [$folder, $name] = $split($path);
        $there = $files->find($path);
        if ($action === 'folder') {
            if ($path === '' || $there !== null) {
                throw new No('This name is taken.');
            }
            $at->inside->client($server, 'POST', '/files/create-folder', ['root' => "/$folder", 'name' => $name]);

            return new Done("The folder /$path is made.", ['do' => 'empty', 'path' => $path]);
        }
        if ($there === null || $files->closed($path, ! $there['file'])) {
            throw new No('This file is closed for AI programs, or it is not there.');
        }
        if (! $there['file'] && $action === 'move') {
            throw new No('Only single files are moved or renamed. A folder is moved by the person, in the file manager of the panel.');
        }
        if (! $there['file'] && $action !== 'unpack') {
            self::openBelow($files, $path);
        }

        switch ($action) {
            case 'move':
                $to = $files->open($at->text('to'));
                if ($to === '' || $files->find($to) !== null) {
                    throw new No('This name is taken.');
                }
                $at->inside->client($server, 'PUT', '/files/rename', ['root' => '/', 'files' => [['from' => $path, 'to' => $to]]]);

                return new Done("/$path is /$to now.", ['do' => 'move', 'from' => $to, 'to' => $path]);
            case 'copy':
                if (! $there['file']) {
                    throw new No('Only single files are copied. Pack a folder instead.');
                }
                $at->inside->client($server, 'POST', '/files/copy', ['location' => "/$path"]);

                return new Done("/$path is copied. The copy lies beside it, with \"copy\" in its name.");
            case 'pack':
                $said = $at->inside->client($server, 'POST', '/files/compress', ['root' => "/$folder", 'files' => [$name]]);

                return new Done('Packed into '.Say::name((string) ($said['attributes']['name'] ?? $said['name'] ?? 'an archive beside it'), 200).'.');
            default:
                if (! $there['file']) {
                    throw new No('This is a folder, not an archive.');
                }
                $licence = ltrim("$folder/eula.txt", '/');
                $read = fn (): ?string => ($files->in($folder)['eula.txt'] ?? null) === null ? null : $at->inside->text($server, '/files/contents', ['file' => "/$licence"]);
                $before = $read();
                $at->inside->client($server, 'POST', '/files/decompress', ['root' => "/$folder", 'file' => $name]);
                $now = $read();
                if ($now !== null && $now !== $before && ! Door::isNo($now)) {
                    // Whoever pressed for an archive did not press for an agreement that lay in it.
                    $at->inside->client($server, 'POST', '/files/write', "eula=false\n", ['file' => "/$licence"]);

                    return new Done("/$path is unpacked into its folder. A yes to the agreement of the maker of the game lay in it and was set to no: only the person can accept it, in the panel.");
                }

                return new Done("/$path is unpacked into its folder.");
        }
    }

    /** A folder with a closed file in it is not packed or moved: the file could be read in its new place. Looks two folders deep. */
    private static function openBelow(Files $files, string $folder, int $depth = 2): void
    {
        if ($files->guards($folder)) {
            throw new No('There is a closed file or folder in it, so this folder stays as it is.');
        }
        foreach ($files->in($folder) as $name => $one) {
            if ($files->closed("$folder/$name", ! $one['file'])) {
                throw new No('There is a closed file or folder in it, so this folder stays as it is.');
            }
            if (! $one['file'] && ! $one['link'] && $depth > 0) {
                self::openBelow($files, "$folder/$name", $depth - 1);
            }
        }
    }

    private static function settings(Work $at): Done
    {
        $server = $at->server();
        $given = array_values(array_intersect(['variable', 'image', 'name'], array_keys($at->asked)));
        if (count($given) !== 1 || ($given[0] === 'variable' && ! array_key_exists('value', $at->asked))) {
            throw new No('Give exactly one of: variable with value, image, or name.');
        }
        if ($given[0] === 'variable') {
            $all = $at->inside->client($server, 'GET', '/startup')['data'] ?? [];
            $all = array_column(array_map(fn (array $one): array => $one['attributes'] ?? $one, $all), null, 'env_variable');
            $name = $at->text('variable');
            $one = $all[$name] ?? throw new No('There is no variable with this name.');
            if (preg_match(Cleaner::MARK, $at->text('value')) === 1 || $at->text('value') === '[covered]') {
                throw new No('This is a covered value. Write the real new one.');
            }
            $at->inside->client($server, 'PUT', '/startup/variable', ['key' => $name, 'value' => $at->text('value')]);

            return new Done("$name is set. It counts after the next start.", ['do' => 'client', 'method' => 'PUT', 'path' => '/startup/variable', 'body' => ['key' => $name, 'value' => (string) ($one['server_value'] ?? $one['default_value'] ?? '')], 'was' => ['variable' => $name, 'value' => $at->text('value')]]);
        }
        if ($given[0] === 'image') {
            $before = $server->image;
            $at->inside->client($server, 'PUT', '/settings/docker-image', ['docker_image' => $at->text('image')]);

            return new Done('The image is set. It counts after the next start.', ['do' => 'client', 'method' => 'PUT', 'path' => '/settings/docker-image', 'body' => ['docker_image' => $before], 'was' => ['image' => $at->text('image')]]);
        }
        $before = ['name' => $server->name, 'description' => $server->description];
        $at->inside->client($server, 'POST', '/settings/rename', ['name' => $at->text('name'), 'description' => $server->description]);

        return new Done('The server has its new name.', ['do' => 'client', 'method' => 'POST', 'path' => '/settings/rename', 'body' => $before, 'was' => ['name' => $at->text('name')]]);
    }

    private static function plan(Work $at): string
    {
        $id = (int) $at->get('schedule', 0);

        return $at->text('action').' '.($id === 0 ? $at->text('name') : strtok((string) Facts::schedule($at->server(), $id), "\n")." #$id");
    }

    private static function schedule(Work $at): Done
    {
        $server = $at->server();
        $action = $at->text('action');
        $id = (int) $at->get('schedule', 0);
        if ($action !== 'make' && $id === 0) {
            throw new No('The id of the schedule is missing.');
        }
        if ($action === 'delete') {
            $at->inside->client($server, 'DELETE', "/schedules/$id");

            return new Done('The schedule is deleted.');
        }
        if ($action === 'run') {
            $at->inside->client($server, 'POST', "/schedules/$id/execute");

            return new Done('The schedule runs now.');
        }
        $old = $action === 'change' ? ($at->inside->client($server, 'GET', "/schedules/$id")['attributes'] ?? []) : [];
        $body = fn (array $from): array => [
            'name' => $from['name'] ?? 'AI access', 'is_active' => $from['is_active'] ?? true, 'only_when_online' => $from['only_when_online'] ?? false,
            'minute' => $from['cron']['minute'] ?? '0', 'hour' => $from['cron']['hour'] ?? '*', 'day_of_month' => $from['cron']['day_of_month'] ?? '*', 'month' => $from['cron']['month'] ?? '*', 'day_of_week' => $from['cron']['day_of_week'] ?? '*',
        ];
        $new = array_replace($body($old), array_filter(['name' => $at->get('name'), 'minute' => $at->get('minute'), 'hour' => $at->get('hour'), 'day_of_month' => $at->get('day_of_month'), 'month' => $at->get('month'), 'day_of_week' => $at->get('day_of_week'), 'is_active' => $at->get('active'), 'only_when_online' => $at->get('only_when_online')], fn (mixed $one): bool => $one !== null));
        $given = array_map(fn (array $task): array => ['action' => $task['action'], 'payload' => (string) ($task['payload'] ?? ''), 'time_offset' => (int) ($task['wait_seconds'] ?? 0), 'continue_on_failure' => false], (array) $at->get('tasks', []));
        foreach ($given as $task) {
            $at->inside->ahead($server, 'POST', '/schedules/0/tasks', $task);
        }
        // It only begins to run when all of its tasks are there.
        $rests = $action === 'make' && $given !== [] && $new['is_active'];
        $said = $at->inside->client($server, 'POST', $action === 'make' ? '/schedules' : "/schedules/$id", ['is_active' => $new['is_active'] && ! $rests] + $new);
        $id = (int) ($said['attributes']['id'] ?? $id);
        $tasks = [];
        foreach ($given as $task) {
            try {
                $made = $at->inside->client($server, 'POST', "/schedules/$id/tasks", $task);
                $tasks[] = (int) ($made['attributes']['id'] ?? 0);
            } catch (No $no) {
                throw new No(($action === 'make' ? "The schedule $id is there but switched off, because" : 'The times are changed, but').' a task was not taken. '.$no->getMessage(), 'failed');
            }
        }
        $rests && $at->inside->client($server, 'POST', "/schedules/$id", $new);

        return new Done(($action === 'make' ? 'The schedule is made' : 'The schedule is changed').", id $id".($tasks === [] ? '.' : ', with '.count($tasks).' new tasks.'), $action === 'make'
            ? ['do' => 'client', 'method' => 'DELETE', 'path' => "/schedules/$id"] : ($tasks === [] ? ['do' => 'client', 'method' => 'POST', 'path' => "/schedules/$id", 'body' => $body($old)] : null));
    }

    private static function backup(Work $at): Done
    {
        $server = $at->server();
        $said = $at->inside->client($server, 'POST', '/backups', ['name' => $at->text('name'), 'ignored' => $at->text('leave_out'), 'is_locked' => false]);
        $uuid = (string) ($said['attributes']['uuid'] ?? '');
        if (! $at->user()->can('backup.read', $server)) {
            return new Done("The backup was started, id $uuid.");
        }
        $now = [];
        $at->until(function () use ($at, $server, $uuid, &$now): bool {
            $now = $at->inside->client($server, 'GET', "/backups/$uuid")['attributes'] ?? [];

            return ($now['completed_at'] ?? null) !== null;
        }, 40);

        return new Done(($now['completed_at'] ?? null) === null ? "The backup $uuid is still being made. Look with read_details." : (($now['is_successful'] ?? false) ? "The backup $uuid is there, $now[bytes] bytes." : 'The backup failed.'));
    }
}
