<?php

declare(strict_types=1);

namespace AiAccess;

use Closure;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** Everything one step has in its hands: one person, one connection, at most one server. */
final class Work
{
    /** The longest a step waits for something. The web server gives up after sixty seconds. */
    private const int LONGEST = 45;

    private ?Cleaner $cleaner = null;

    public readonly Inside $inside;

    /** @param array<string, mixed> $asked */
    public function __construct(public readonly Gate $gate, public readonly ?Server $on, public readonly array $asked)
    {
        $this->inside = new Inside($gate);
    }

    public function server(): Server
    {
        return $this->on ?? throw No::server();
    }

    public function user(): User
    {
        return $this->gate->user;
    }

    public function get(string $field, mixed $otherwise = null): mixed
    {
        return $this->asked[$field] ?? $otherwise;
    }

    public function text(string $field, string $otherwise = ''): string
    {
        return (string) ($this->asked[$field] ?? $otherwise);
    }

    /** Takes passwords out of everything that goes to the program. */
    public function cleaner(): Cleaner
    {
        return $this->cleaner ??= new Cleaner($this->on === null ? [] : Cleaner::secrets($this->on));
    }

    public function clean(string $text): string
    {
        return $this->cleaner()->clean(Say::plain($text));
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  list<string>  $raw
     * @return array<array-key, mixed>
     */
    public function covered(array $data, array $raw = []): array
    {
        return Cover::over($data, $this->clean(...), $raw);
    }

    public function files(): Files
    {
        return new Files($this);
    }

    /** Whether this step may also look at something of another group, for a more useful answer. */
    public function also(string $group, string ...$rights): bool
    {
        return $this->gate->open('look', $group) && array_all($rights, fn (string $right): bool => $this->user()->can($right, $this->server()));
    }

    /**
     * Waits until something is so. Every second it is asked whether the connection still holds, so "stop now" also ends a waiting step.
     *
     * @param  Closure(): bool  $so
     */
    public function until(Closure $so, int $seconds): bool
    {
        $end = microtime(true) + min($seconds, self::LONGEST);
        while (true) {
            $this->gate->still();
            if ($so()) {
                return true;
            }
            if (microtime(true) >= $end) {
                return false;
            }
            usleep(1_000_000);
        }
    }
}
