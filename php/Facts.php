<?php

declare(strict_types=1);

namespace AiAccess;

use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Schedule;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/**
 * What the numbers in a waiting step stand for, as the panel knows it. A program sends "delete #12"; whoever presses has to see that 12 is the
 * server "Production", whatever name the program put beside it.
 */
final class Facts
{
    /**
     * @param  array<array-key, mixed>  $asked
     * @return array<string, string> by the name of the field
     */
    public static function of(string $tool, array $asked, ?Server $server, ?int $connection): array
    {
        $found = [];
        foreach ($asked as $field => $value) {
            $said = is_scalar($value) ? self::one("$tool.$field", $value, $asked, $server, $connection) : null;
            if ($said !== null) {
                $found[(string) $field] = $said;
            }
        }

        return $found;
    }

    /** @param array<array-key, mixed> $asked */
    private static function one(string $what, mixed $value, array $asked, ?Server $server, ?int $connection): ?string
    {
        $user = fn (mixed $id): ?string => User::query()->find($id)?->username;

        return match ($what) {
            'panel_server.id' => Server::query()->find($value)?->name,
            'panel_server.owner' => $user($value),
            'panel_server.egg', 'panel_egg.id' => Egg::query()->find($value)?->name,
            'panel_user.id' => $user($value),
            'panel_node.id' => Node::query()->find($value)?->name,
            'panel_server.allocation', 'panel_node.allocation' => ($port = Allocation::query()->find($value)) === null ? null : "$port->ip:$port->port",
            'manage_people.person' => User::query()->where('uuid', (string) $value)->value('username'),
            'manage_backup.backup' => $server === null ? null : (($one = Backup::query()->where('server_id', $server->id)->where('uuid', (string) $value)->first()) === null ? null : "$one->name, $one->created_at"),
            'change_schedule.schedule' => $server === null ? null : self::schedule($server, (int) $value),
            'take_back.step' => ($step = Step::query()->with('server')->where('connection_id', $connection)->where('uuid', (string) $value)->first()) === null ? null : trim("$step->tool: $step->about").($step->server === null ? '' : ', '.$step->server->name),
            default => null,
        };
    }

    /** With everything it runs, one task in each line. */
    public static function schedule(Server $server, int $id): ?string
    {
        $one = Schedule::query()->with('tasks')->where('server_id', $server->id)->find($id);

        return $one === null ? null : implode("\n", [$one->name, ...$one->tasks->sortBy('sequence_id')->map(fn ($task): string => "$task->action: $task->payload")->all()]);
    }

    /** What a person reads: signs that cannot be seen or turn the writing around stand there by their number. */
    public static function visible(string $text): string
    {
        $line = fn (string $one): string => implode('', array_map(fn (array $piece): string => isset($piece[1]) ? ($piece[0] === 'TAB' ? "\t" : "[$piece[0]]") : $piece[0], Signs::pieces($one)));

        return implode("\n", array_map($line, preg_split('~\r?\n~', $text) ?: []));
    }
}
