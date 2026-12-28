<?php

declare(strict_types=1);

namespace AiAccess;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Pterodactyl\Models\Server;

/** The page of one server: what AI programs did here. */
final class ServerController
{
    public function show(Request $request, Server $server): JsonResponse
    {
        $user = $request->user();
        $before = $request->validate(['before' => 'nullable|uuid'])['before'] ?? null;
        // Whoever may read the log of the server sees every step here, everybody else their own.
        $all = $user->can('activity.read', $server);
        $steps = AccountController::page(Step::query()->with('link', 'server')->where('server_id', $server->id)->when(! $all, fn ($query) => $query->where('user_id', $user->id)), $before);
        $people = Step::query()->whereIn('aiax_steps.uuid', array_column($steps['steps'], 'id'))->join('users', 'users.id', '=', 'aiax_steps.user_id')->pluck('users.username', 'aiax_steps.uuid');
        $mine = Step::query()->whereIn('uuid', array_column($steps['steps'], 'id'))->where('user_id', $user->id)->pluck('uuid')->flip();

        return new JsonResponse([
            'steps' => array_map(fn (array $one): array => ['person' => $people[$one['id']] ?? '', 'mine' => isset($mine[$one['id']]), 'back' => $one['back'] && isset($mine[$one['id']])] + $one, $steps['steps']), 'more' => $steps['more'],
            'waiting' => AccountController::waiting(Step::query()->where('user_id', $user->id)->where('server_id', $server->id)), 'level' => Rules::planned($server),
        ]);
    }
}
