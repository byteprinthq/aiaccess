<?php

declare(strict_types=1);

namespace AiAccess\Tools;

use AiAccess\Done;
use AiAccess\Facts;
use AiAccess\Files;
use AiAccess\No;
use AiAccess\Tool;
use AiAccess\Work;

/** Steps that cannot be undone, or that let other people in. Each of them waits for a press in the panel. */
final class Whole
{
    /** @return list<Tool> */
    public static function all(): array
    {
        return [
            new Tool('manage_backup', 'everything', 'restore', 'Brings a backup back over the files that are there now, deletes one, or locks one against deleting. Bringing back and deleting wait for a press of the person.',
                ['action' => ['type' => 'string', 'enum' => ['restore', 'delete', 'lock', 'unlock']], 'backup' => ['type' => 'string', 'maxLength' => 36, 'description' => 'The uuid from read_details.'], 'delete_first' => ['type' => 'boolean', 'description' => 'For restore: delete all files of the server first.']],
                ['action', 'backup'], self::backup(...), says: fn (Work $at): string => $at->text('action').' '.(Facts::of('manage_backup', ['backup' => $at->text('backup')], $at->on, null)['backup'] ?? $at->text('backup')), locks: true),
            new Tool('manage_database', 'everything', 'databases', 'Makes a database for a server or deletes one with everything in it. The password is shown to the person in the panel, never here. Deleting waits for a press.',
                ['action' => ['type' => 'string', 'enum' => ['make', 'delete']], 'name' => ['type' => 'string', 'maxLength' => 48, 'description' => 'For make.'], 'database' => ['type' => 'string', 'maxLength' => 60, 'description' => 'For delete: the id from read_details.'], 'from' => ['type' => 'string', 'maxLength' => 15, 'description' => 'For make: from which addresses it may be used, % for all.']],
                ['action'], self::database(...), says: fn (Work $at): string => $at->text('action').' '.$at->text('name').$at->text('database')),
            new Tool('manage_people', 'everything', 'people', 'Lets a person into a server, changes what they may do, or takes them out. Always waits for a press. Nobody can be given a right that the person of this connection does not have.',
                ['action' => ['type' => 'string', 'enum' => ['invite', 'change', 'remove']], 'email' => ['type' => 'string', 'maxLength' => 191, 'description' => 'For invite.'], 'person' => ['type' => 'string', 'maxLength' => 36, 'description' => 'For change and remove: the uuid from read_details.'], 'permissions' => ['type' => 'array', 'maxItems' => 100, 'items' => ['type' => 'string', 'maxLength' => 80], 'description' => 'Such as control.console, control.start, file.read.']],
                ['action'], self::people(...), says: fn (Work $at): string => $at->text('action').' '.($at->text('action') === 'invite' ? $at->text('email') : (Facts::of('manage_people', ['person' => $at->text('person')], null, null)['person'] ?? $at->text('person')))),
            new Tool('delete_files', 'everything', 'delete', 'Deletes files or folders for good. Waits for a press. If you only want something out of the way, move it with manage_files instead.',
                ['paths' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 100, 'items' => ['type' => 'string', 'maxLength' => 1000]]], ['paths'], self::files(...), says: fn (Work $at): string => implode(', ', (array) $at->get('paths')), locks: true, mark: fn (Work $at): string => implode("\n", array_map(fn (string $path): string => Files::mark($at->inside, $at->server(), $at->files()->open($path)), (array) $at->get('paths')))),
            new Tool('reinstall_server', 'everything', 'reinstall', 'Runs the installation of the server again. It can delete or write over files. Waits for a press. Make a backup first.', [], [], self::reinstall(...), locks: true),
        ];
    }

    private static function id(string $given, string $form = '~^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$~D'): string
    {
        return preg_match($form, $given) === 1 ? $given : throw new No('This is not an id.');
    }

    private static function backup(Work $at): Done
    {
        $server = $at->server();
        $id = self::id($at->text('backup'));
        $one = $at->inside->client($server, 'GET', "/backups/$id")['attributes'] ?? [];
        $locked = (bool) ($one['is_locked'] ?? false);
        switch ($at->text('action')) {
            case 'restore':
                $at->inside->client($server, 'POST', "/backups/$id/restore", ['truncate' => (bool) $at->get('delete_first', false)]);

                return new Done('The backup is being brought back. The server cannot be started meanwhile; look_at_server shows when it is ready.');
            case 'delete':
                $at->inside->client($server, 'DELETE', "/backups/$id");

                return new Done('The backup is deleted.');
            default:
                $lock = $at->text('action') === 'lock';
                if ($lock === $locked) {
                    throw new No('It is like that already.');
                }
                $at->inside->client($server, 'POST', "/backups/$id/lock");

                return new Done($lock ? 'The backup is locked.' : 'The backup is unlocked.', ['do' => 'client', 'method' => 'POST', 'path' => "/backups/$id/lock"]);
        }
    }

    private static function database(Work $at): Done
    {
        $server = $at->server();
        if ($at->text('action') === 'make') {
            $said = $at->inside->client($server, 'POST', '/databases', ['database' => $at->text('name'), 'remote' => $at->text('from', '%')]);
            $one = $said['attributes'] ?? [];

            return Done::data(['made' => array_intersect_key($one, array_flip(['id', 'name', 'username', 'host'])), 'password' => 'It stands in the panel, on the page Databases of this server. The person has to enter it.']);
        }
        $id = self::id($at->text('database'), '~^[A-Za-z0-9]{1,60}$~D');
        $at->inside->client($server, 'DELETE', "/databases/$id");

        return new Done('The database is deleted.');
    }

    private static function people(Work $at): Done
    {
        $server = $at->server();
        $rights = array_values((array) $at->get('permissions', []));
        if ($at->text('action') === 'invite') {
            if ($rights === []) {
                throw new No('The permissions are missing.');
            }
            $at->inside->client($server, 'POST', '/users', ['email' => $at->text('email'), 'permissions' => $rights]);

            return new Done('The person is invited.');
        }
        $id = self::id($at->text('person'));
        if ($at->text('action') === 'remove') {
            $at->inside->client($server, 'DELETE', "/users/$id");

            return new Done('The person is out.');
        }
        $before = $at->inside->client($server, 'GET', "/users/$id")['attributes']['permissions'] ?? null;
        if ($rights === []) {
            throw new No('The permissions are missing.');
        }
        $at->inside->client($server, 'POST', "/users/$id", ['permissions' => $rights]);

        return new Done('The rights are changed.', is_array($before) ? ['do' => 'client', 'method' => 'POST', 'path' => "/users/$id", 'body' => ['permissions' => $before]] : null);
    }

    private static function files(Work $at): Done
    {
        $files = $at->files();
        $paths = [];
        foreach ((array) $at->get('paths') as $given) {
            $path = $files->open((string) $given);
            $one = $files->find($path);
            if ($one === null || $files->closed($path, ! $one['file'])) {
                throw new No('One of these is closed for AI programs, or it is not there: /'.$path);
            }
            $paths[] = $path;
        }
        $at->inside->client($at->server(), 'POST', '/files/delete', ['root' => '/', 'files' => $paths]);

        return new Done('Deleted: '.count($paths).'.');
    }

    private static function reinstall(Work $at): Done
    {
        $at->inside->client($at->server(), 'POST', '/settings/reinstall');

        return new Done('The installation runs. look_at_server shows "installation": "ready" when it is through.');
    }
}
