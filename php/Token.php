<?php

declare(strict_types=1);

namespace AiAccess;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A code, a token or a key. The word itself is given out once and never kept.
 *
 * @property int $id
 * @property int $connection_id
 * @property string $kind code, access, refresh or key
 * @property array<string, string>|null $bound what a code belongs to
 * @property \Carbon\CarbonImmutable|null $ends_at
 * @property \Carbon\CarbonImmutable|null $used_at
 * @property Connection $link
 */
final class Token extends Model
{
    protected $table = 'aiax_tokens';

    protected $guarded = [];

    protected $casts = ['bound' => 'array', 'ends_at' => 'immutable_datetime', 'used_at' => 'immutable_datetime'];

    public const ?string UPDATED_AT = null;

    public const int CODE = 60;

    public const int ACCESS = 900;

    public const int REFRESH = 2_592_000;

    /** A program that lost the answer asks a second time at once. Later, a used one was stolen. */
    private const int TWICE = 20;

    private const array NAMES = ['code' => 'aiac_', 'access' => 'aiat_', 'refresh' => 'aiar_', 'key' => 'aiak_'];

    /** @return BelongsTo<Connection, $this> */
    public function link(): BelongsTo
    {
        return $this->belongsTo(Connection::class, 'connection_id');
    }

    /** @param array<string, string>|null $bound */
    public static function make(Connection $connection, string $kind, ?int $seconds, ?array $bound = null): string
    {
        $word = self::NAMES[$kind].rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        self::query()->create(['connection_id' => $connection->id, 'kind' => $kind, 'hash' => hash('sha256', $word), 'bound' => $bound, 'ends_at' => $seconds === null ? null : now()->addSeconds($seconds)]);

        return $word;
    }

    public static function look(string $word, string ...$kinds): ?self
    {
        if (preg_match('~^aia[ctrk]_[\w-]{43}$~D', $word) !== 1) {
            return null;
        }

        return self::query()->with('link')->where('hash', hash('sha256', $word))->whereIn('kind', $kinds)->first();
    }

    public function lives(): bool
    {
        return $this->ends_at === null || $this->ends_at->isFuture();
    }

    /** Uses it up. Of two that come at once only one gets a yes. */
    public function spend(): bool
    {
        return self::query()->whereKey($this->id)->whereNull('used_at')->update(['used_at' => now()]) === 1;
    }

    public function justUsed(): bool
    {
        return $this->used_at !== null && $this->used_at->isAfter(now()->subSeconds(self::TWICE));
    }

    /** @return array{access_token: string, token_type: string, expires_in: int, refresh_token: string, scope: string} */
    public static function pair(Connection $connection): array
    {
        self::query()->where('connection_id', $connection->id)->where('ends_at', '<', now())->delete();
        $rest = $connection->ends_at === null ? self::REFRESH : (int) max(1, now()->diffInSeconds($connection->ends_at));

        return [
            'access_token' => self::make($connection, 'access', min(self::ACCESS, $rest)), 'token_type' => 'Bearer', 'expires_in' => min(self::ACCESS, $rest),
            'refresh_token' => self::make($connection, 'refresh', min(self::REFRESH, $rest)), 'scope' => $connection->level,
        ];
    }
}
