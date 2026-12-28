<?php

declare(strict_types=1);

namespace AiAccess;

use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Schedule;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Subuser;
use Pterodactyl\Models\User;

/** The way back of a step, asked with the rights of whoever takes it. */
final class Back
{
    /**
     * The way back with a fingerprint of how things are right after the step. What changed since then is not written over.
     *
     * @param  array<string, mixed>  $way
     * @return array<string, mixed>
     */
    public static function kept(array $way, Work $at): array
    {
        return $way + ['seen' => self::now($way, $at->inside, $at->on)];
    }

    /** @param array<string, mixed> $way */
    private static function now(array $way, Inside $inside, ?Server $server): ?string
    {
        $some = fn (mixed $one, array $names): string => hash('sha256', (string) json_encode($one === null ? null : array_intersect_key($one->getAttributes(), array_flip($names))));
        if ($way['do'] === 'move' && $server !== null) {
            return Files::mark($inside, $server, $way['from']);
        }
        if ($way['do'] === 'admin') {
            preg_match('~^/(servers|users|nodes|eggs)/([\w-]+)(?:/(\w+))?$~D', $way['path'], $found);
            $one = match ($found[1] ?? '') {
                'servers' => Server::query()->where('uuid', $found[2])->first(),
                'users' => User::query()->find($found[2]),
                'nodes' => Node::query()->find($found[2]),
                'eggs' => Egg::query()->find($found[2]),
                default => null,
            };

            return $one === null ? null : $some($one, [...array_keys((array) ($way['body'] ?? [])), 'image', 'status', 'docker_images']).($one instanceof Server && ($found[3] ?? '') === 'startup' ? hash('sha256', (string) json_encode([$one->startup, Console::values($one)])) : '');
        }
        if ($way['do'] !== 'client' || $server === null) {
            return null;
        }
        if (preg_match('~^/schedules/(\d+)$~D', $way['path'], $found) === 1) {
            $one = Schedule::query()->with('tasks')->where('server_id', $server->id)->find($found[1]);

            return $some($one, ['name', 'is_active', 'only_when_online', 'cron_minute', 'cron_hour', 'cron_day_of_month', 'cron_month', 'cron_day_of_week'])
                .hash('sha256', (string) json_encode($one?->tasks->map(fn ($task): array => [$task->id, $task->action, $task->payload, $task->time_offset])->all()));
        }
        if (preg_match('~^/users/([0-9a-f-]{36})$~D', $way['path'], $found) === 1) {
            return $some(Subuser::query()->where('server_id', $server->id)->whereHas('user', fn ($query) => $query->where('uuid', $found[1]))->first(), ['permissions']);
        }
        if (preg_match('~^/backups/([0-9a-f-]{36})/lock$~D', $way['path'], $found) === 1) {
            return $some(Backup::query()->where('server_id', $server->id)->where('uuid', $found[1])->first(), ['is_locked']);
        }

        return null;
    }

    public static function take(Step $step, Inside $inside): string
    {
        $way = $step->back ?? throw new No('This step cannot be taken back.');
        $on = $step->server_id === null ? null : Server::query()->find($step->server_id);
        if (($way['seen'] ?? null) !== null && ! hash_equals((string) $way['seen'], (string) self::now($way, $inside, $on))) {
            throw new No('Somebody changed this since then, so it stays as it is.', 'failed');
        }
        if ($way['do'] === 'admin') {
            $inside->admin($way['method'], $way['path'], $way['body'] ?? null);

            return 'Taken back.';
        }
        $server = Server::query()->find($step->server_id) ?? throw No::server();
        switch ($way['do']) {
            case 'file':
                $path = $way['path'];
                $now = $inside->text($server, '/files/contents', ['file' => "/$path"]);
                if (! hash_equals($way['new'], hash('sha256', $now))) {
                    throw new No('Somebody changed this file since then, so it stays as it is.', 'failed');
                }
                $old = $way['old'] === null ? null : (string) base64_decode($way['old'], true);
                if ($old === null) {
                    $inside->client($server, 'POST', '/files/delete', ['root' => '/', 'files' => [$path]]);

                    return "/$path was new and is gone again.";
                }
                $inside->client($server, 'POST', '/files/write', $old, ['file' => "/$path"]);

                return "/$path is as it was before.";
            case 'move':
                $inside->client($server, 'PUT', '/files/rename', ['root' => '/', 'files' => [['from' => $way['from'], 'to' => $way['to']]]]);

                return "/$way[to] is where it was.";
            case 'empty':
                if (($inside->client($server, 'GET', '/files/list', query: ['directory' => '/'.$way['path']])['data'] ?? []) !== []) {
                    throw new No('There is something in this folder by now, so it stays.', 'failed');
                }
                $inside->client($server, 'POST', '/files/delete', ['root' => '/', 'files' => [$way['path']]]);

                return 'The empty folder is gone.';
            case 'extension':
                $inside->extension($way['id'], $server, $way['method'], $way['path'], $way['body'] ?? []);

                return 'Taken back by the extension '.$way['id'].'.';
            default:
                self::same($way['was'] ?? [], $server, $inside);
                $inside->client($server, $way['method'], $way['path'], $way['body'] ?? null);

                return 'Taken back.';
        }
    }

    /** @param array<string, string> $was */
    private static function same(array $was, Server $server, Inside $inside): void
    {
        $now = match (true) {
            isset($was['variable']) => array_column(array_map(fn (array $one): array => $one['attributes'] ?? $one, $inside->client($server, 'GET', '/startup')['data'] ?? []), 'server_value', 'env_variable')[$was['variable']] ?? '',
            isset($was['image']) => $server->image,
            isset($was['name']) => $server->name,
            default => null,
        };
        if ($now !== null && (string) $now !== ($was['value'] ?? $was['image'] ?? $was['name'])) {
            throw new No('Somebody changed this since then, so it stays as it is.', 'failed');
        }
    }
}
