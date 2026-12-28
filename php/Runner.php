<?php

declare(strict_types=1);

namespace AiAccess;

use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;
use Throwable;

/** Lets a step happen: checks it, keeps it waiting for a press where that is needed, writes it down. */
final class Runner
{
    /** How many steps of one person may wait for a press at the same time. */
    private const int WAITING = 5;

    /**
     * What a program asks for.
     *
     * @param  array<array-key, mixed>  $given
     * @return array{string, bool} the text, and whether it is a no
     */
    public static function call(Gate $gate, Tool $tool, array $given, string $ip): array
    {
        if (! RateLimiter::attempt('aiax:steps:'.$gate->connection->id, Rules::number('per_minute'), fn (): bool => true) || ! RateLimiter::attempt('aiax:person:'.$gate->user->id, Rules::number('per_minute') * 2, fn (): bool => true)) {
            return ['Too many steps in one minute. Wait a minute before you go on.', true];
        }
        $step = null;
        try {
            [$at, $about] = self::ready($gate, $tool, $given);
            if ($tool->quiet) {
                return [self::slot($gate, fn (): string => ($tool->does)($at)->text), false];
            }

            try {
                return self::slot($gate, function () use ($gate, $tool, $at, $about, $ip, &$step): array {
                    $step = self::write($gate, $tool, $at, $about, 'running', $ip);

                    return $tool->name === 'take_back' ? self::back($step, $at) : self::does($step, $tool, $at);
                });
            } catch (Waits) {
                // The door stopped it before anything went out.
                $step?->delete();

                return self::wait($gate, $tool, $at, $about, $ip);
            }
        } catch (No $no) {
            return [$no->getMessage(), true];
        } catch (Trouble $trouble) {
            return [$trouble->getMessage(), true];
        } catch (Throwable $problem) {
            report($problem);

            return ['Something went wrong inside the panel. Its log has the reason.', true];
        }
    }

    /**
     * Everything that has to be true before a step may happen. Asked again when it is pressed.
     *
     * @param  array<array-key, mixed>  $given
     * @return array{Work, string}
     */
    private static function ready(Gate $gate, Tool $tool, array $given): array
    {
        $gate->still();
        if (! $tool->open($gate)) {
            throw new No('This step is closed for this connection. The person can open it in the panel, on the page AI access of their account. Do not try to reach the same in another way.');
        }
        $asked = $tool->check($given);
        $server = null;
        if ($tool->server) {
            $server = $gate->server((string) $asked['server']);
            if (! Level::has($gate->levelOn($server), $tool->level)) {
                throw new No('This server allows AI programs less than this. That is a rule of the owner of the panel.');
            }
        }
        if (! $tool->reads && $server !== null && $server->isSuspended()) {
            throw new No('This server is suspended, so nothing is changed on it.');
        }
        $at = new Work($gate, $server, $asked);
        $about = $tool->says === null ? '' : $at->clean(Say::name(($tool->says)($at), 600));

        return [$at, mb_substr($about, 0, 290)];
    }

    /** @return array{string, bool} */
    private static function wait(Gate $gate, Tool $tool, Work $at, string $about, string $ip): array
    {
        $waits = Step::query()->where('user_id', $gate->user->id)->where('state', 'waiting')->where('waits_until', '>', now())->get();
        $hash = self::hash($tool->name, $at->asked);
        $same = $waits->first(fn (Step $one): bool => $one->connection_id === $gate->connection->id && $one->asked_hash === $hash);
        if ($same === null && $waits->count() >= self::WAITING) {
            return ['There are already '.self::WAITING.' steps that wait for a press. Ask the person to look at them first.', true];
        }
        $step = $same ?? self::write($gate, $tool, $at, $about, 'waiting', $ip);

        return ["This step has not happened. It is not known to be harmless, so the person has to press for it in the panel: AI access in their account".($at->on === null ? '' : ', or the page AI access of the server').". Tell them what you want to do and why. Then ask check_step with the id $step->uuid. It waits for ten minutes.", false];
    }

    /** The person pressed. Runs exactly what was written down, once. */
    public static function press(Step $step, string $ip): Step
    {
        $gate = Gate::of($step->link, $ip);
        $tool = Tools::known($step->tool);
        if ($gate === null || $tool === null || $step->asked === null || ! hash_equals((string) $step->asked_hash, self::hash($step->tool, $step->asked))) {
            throw new Trouble('step_gone', status: 409);
        }
        if ($step->now() !== 'waiting' || ! $step->turn('waiting', 'running')) {
            throw new Trouble('step_gone', status: 409);
        }
        try {
            [$at] = self::ready($gate, $tool, (array) $step->asked);
            $at->inside->pressed = true;
            self::slot($gate, fn (): array => $tool->name === 'take_back' ? self::back($step, $at) : self::does($step, $tool, $at, true));
        } catch (No|Trouble $no) {
            $step->finish('failed', $no->getMessage());
        } catch (Throwable $problem) {
            report($problem);
            $step->finish('failed', 'Something went wrong inside the panel.');
        }

        return $step->refresh();
    }

    /** @return array{string, bool} */
    private static function does(Step $step, Tool $tool, Work $at, bool $pressed = false): array
    {
        $lock = null;
        try {
            $lock = $tool->locks && $at->on !== null ? self::alone($at->on) : null;
            // Between the question and now somebody may have changed what this is about. From here on nobody else of ours does.
            if ($pressed && $step->seen !== null && ! hash_equals((string) $step->seen, hash('sha256', ($tool->mark)($at)))) {
                throw new No('What this step is about was changed after it was asked for, so the press does not count for it. Look again and ask again.', 'failed');
            }
            $done = Inside::marked($at->gate->connection->name, fn (): Done => ($tool->does)($at));
            $step->finish('done', $done->text, $done->back === null ? null : Back::kept($done->back, $at));

            return [$done->text.($done->back === null ? '' : "\nThis can be taken back: step $step->uuid."), false];
        } catch (Waits $waits) {
            throw $waits;
        } catch (No $no) {
            $step->finish($no->state, $no->getMessage());

            return [$no->getMessage(), true];
        } catch (Trouble $trouble) {
            $step->finish('failed', $trouble->getMessage());

            return [$trouble->getMessage(), true];
        } catch (Throwable $problem) {
            report($problem);
            $step->finish('failed', 'Something went wrong inside the panel.');

            return ['Something went wrong inside the panel. Its log has the reason.', true];
        } finally {
            $lock?->release();
            $step->state === 'running' || self::log($step, $at->on);
        }
    }

    /** @return array{string, bool} */
    private static function back(Step $step, Work $at): array
    {
        try {
            $old = Step::query()->with('link')->where('connection_id', $at->gate->connection->id)->where('uuid', $at->text('step'))->first();
            $tool = $old === null ? null : Tools::known($old->tool);
            if ($old === null || $old->back === null || $tool === null) {
                throw new No('There is no such step, or it cannot be taken back.');
            }
            // Taking back needs what the step itself needed, now.
            if (! $tool->open($at->gate)) {
                throw new No('This step is closed for this connection by now.');
            }
            if ($old->server_id !== null) {
                $server = Server::query()->find($old->server_id);
                if ($server === null || ! $at->gate->reaches($server) || ! Level::has($at->gate->levelOn($server), $tool->level)) {
                    throw No::server();
                }
                $step->forceFill(['server_id' => $server->id])->save();
            }
            // Taking back is a change like any other, and what it brings back may be worse than what is there.
            $at->inside->always = true;
            $text = self::takeBack($old, $at->gate, $at->gate->connection->name, $at->inside);
            $step->finish('done', $text);

            return [$text, false];
        } catch (No $no) {
            $step->finish($no->state, $no->getMessage());

            return [$no->getMessage(), true];
        } finally {
            $step->refresh()->state === 'running' || self::log($step, $step->server);
        }
    }

    /** Once, by the program or by the person at the panel. */
    public static function takeBack(Step $step, Stands $who, ?string $program = null, ?Inside $inside = null): string
    {
        $server = $step->server_id === null ? null : Server::query()->find($step->server_id);
        $lock = $server === null ? null : self::alone($server);
        try {
            if ($step->back === null || ! $step->turn('done', 'undoing')) {
                throw new No('This step was taken back already, or it cannot be.');
            }
            try {
                $text = $program === null ? Back::take($step, new Inside($who)) : Inside::marked($program, fn (): string => Back::take($step, $inside ?? new Inside($who)));
            } catch (Throwable $problem) {
                $step->turn('undoing', 'done');
                throw $problem;
            }
            $step->forceFill(['state' => 'undone', 'back' => null])->save();

            return $text;
        } finally {
            $lock?->release();
        }
    }

    /** @param array<array-key, mixed> $asked */
    private static function hash(string $tool, array $asked): string
    {
        return hash('sha256', $tool."\0".json_encode($asked, JSON_THROW_ON_ERROR));
    }

    private static function write(Gate $gate, Tool $tool, Work $at, string $about, string $state, string $ip): Step
    {
        $waits = $state === 'waiting';

        return Step::query()->create([
            'uuid' => (string) Str::uuid(), 'connection_id' => $gate->connection->id, 'user_id' => $gate->user->id, 'server_id' => $at->on?->id, 'tool' => $tool->name, 'group' => $tool->group, 'level' => $tool->level, 'about' => $about, 'state' => $state,
            'asked' => $waits ? $at->asked : null, 'asked_hash' => $waits ? self::hash($tool->name, $at->asked) : null, 'seen' => $waits && $tool->mark !== null ? hash('sha256', ($tool->mark)($at)) : null, 'ip' => $ip, 'waits_until' => $waits ? now()->addSeconds(Step::WAITS) : null,
        ]);
    }

    /** One at a time changes files and settings of a server, and nobody while another extension is at it. */
    private static function alone(Server $server): Lock
    {
        $lock = Others::lock($server);
        if (! $lock->get()) {
            throw new No('Somebody else is changing something on this server right now. Try it again in a moment.', 'failed');
        }
        try {
            if (Others::atWork($server)) {
                throw new No('Another job is running on this server right now, for example a backup or an update. Try it again when it is through.', 'failed');
            }
        } catch (Throwable $problem) {
            $lock->release();
            throw $problem instanceof No ? $problem : new No('This server cannot be changed right now: it is suspended, being installed or being moved.', 'failed');
        }

        return $lock;
    }

    /**
     * So many at once and no more: every step keeps one process of the panel busy.
     *
     * @template T
     *
     * @param  Closure(): T  $does
     * @return T
     */
    private static function slot(Gate $gate, Closure $does): mixed
    {
        $held = [];
        try {
            foreach (["aiax:whole" => Rules::number('whole'), 'aiax:one:'.$gate->user->id => Rules::number('at_once')] as $name => $most) {
                $got = null;
                for ($n = 0; $n < $most && $got === null; $n++) {
                    $lock = Cache::lock("$name:$n", 90);
                    $lock->get() && $got = $lock;
                }
                $held[] = $got ?? throw new No('Too many steps are running at the same time. Wait until one has ended.');
            }

            return $does();
        } finally {
            foreach ($held as $lock) {
                $lock->release();
            }
        }
    }

    private static function log(Step $step, ?Server $server): void
    {
        rescue(function () use ($step, $server): void {
            $line = Activity::event(($server === null ? 'user' : 'server').':aiaccess.step')->actor($step->link->user)->property(['program' => $step->link->name, 'step' => $step->tool, 'about' => $step->about, 'state' => $step->state]);
            $line->subject($server ?? $step->link->user)->log();
        });
    }
}
