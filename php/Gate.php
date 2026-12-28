<?php

declare(strict_types=1);

namespace AiAccess;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Symfony\Component\HttpFoundation\IpUtils;

/** Who stands at the address, and whether that still holds. Asked at the start, before every single thing a step does, and while it waits. */
final class Gate implements Stands
{
    /** So many wrong tokens a minute from one address, then it hears nothing any more. */
    private const int WRONG = 20;

    public Connection $connection;

    public User $user;

    private function __construct(private readonly int $connectionId, private readonly int $userId, private readonly string $ip, private readonly bool $fromProgram = true) {}

    /** Only what stands behind "Bearer" counts. Cookies, sessions and keys of the panel open nothing here. */
    public static function bearer(Request $request): ?self
    {
        $ip = (string) $request->ip();
        if (preg_match('~^Bearer +(\S{1,200})$~iD', trim((string) $request->headers->get('Authorization')), $found) !== 1) {
            return null;
        }
        $token = Token::look($found[1], 'access', 'key');
        if ($token === null || ! $token->lives() || ! $token->link->lives()) {
            if (! RateLimiter::attempt("aiax:wrong:$ip", self::WRONG, fn (): bool => true)) {
                throw new Trouble('slower', status: 429);
            }

            return null;
        }
        $gate = new self($token->connection_id, $token->link->user_id, $ip);
        if (! $gate->holds()) {
            return null;
        }
        // Once a minute is enough to say when it was last here.
        if ($gate->connection->used_at === null || $gate->connection->used_at->isBefore(now()->subMinute()) || $gate->connection->used_ip !== $ip) {
            Connection::query()->whereKey($gate->connectionId)->update(['used_at' => now(), 'used_ip' => $ip]);
        }

        return $gate;
    }

    /** For a press in the panel: there the person is the one who asks. */
    public static function of(Connection $connection, string $ip): ?self
    {
        $gate = new self($connection->id, $connection->user_id, $ip, false);

        return $gate->holds() ? $gate : null;
    }

    /** Reads everything anew: the switch, the person, the connection. */
    public function holds(): bool
    {
        Rules::anew();
        $connection = Connection::query()->find($this->connectionId);
        $user = User::query()->find($this->userId);
        if ($connection === null || $user === null || ! $connection->lives() || ! Rules::on() || ! Rules::lets($user)) {
            return false;
        }
        // The address a key is tied to is the address of the program, not of the person who presses.
        if ($this->fromProgram && $connection->ips !== [] && ! IpUtils::checkIp($this->ip, $connection->ips)) {
            return false;
        }
        [$this->connection, $this->user] = [$connection, $user];

        return true;
    }

    /** Before everything a step does. */
    public function still(): void
    {
        if (! $this->holds()) {
            throw new No('This connection was ended or AI access was switched off. The step stopped here.', 'stopped');
        }
    }

    public function user(): User
    {
        return $this->user;
    }

    public function mayPanel(): bool
    {
        return $this->level() === 'panel' && $this->user->root_admin;
    }

    public function level(): string
    {
        return $this->connection->height($this->user);
    }

    /** Whether steps of this group are open to this connection at all. */
    public function open(string $level, string $group): bool
    {
        return Level::has($this->level(), $level) && ! in_array($group, $this->connection->off, true);
    }

    /** One of the servers of this connection as it is right now. Everything else gets the same answer, whether it is there or not. */
    public function server(string $given): Server
    {
        if (preg_match('~^[a-f0-9]{8}$|^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$~D', $given) !== 1) {
            throw No::server();
        }
        $server = Server::query()->where(strlen($given) === 8 ? 'uuidShort' : 'uuid', $given)->first();
        if ($server === null || ! $this->reaches($server)) {
            throw No::server();
        }

        return $server;
    }

    public function reaches(Server $server): bool
    {
        $chosen = $this->connection->servers;
        if ($chosen !== null && ! in_array($server->uuid, $chosen, true)) {
            return false;
        }
        $own = $server->owner_id === $this->user->id || $server->subusers()->where('user_id', $this->user->id)->exists();

        // An administrator reaches servers of others only when they were chosen by name, or with the level for the whole panel.
        return ($own || ($this->user->root_admin && ($chosen !== null || $this->level() === 'panel'))) && Rules::planned($server) !== '';
    }

    /** The level on this server: its plan may allow less. */
    public function levelOn(Server $server): string
    {
        return Level::lower($this->level(), Level::lower(Rules::planned($server), 'everything'));
    }
}
