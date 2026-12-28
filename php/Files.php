<?php

declare(strict_types=1);

namespace AiAccess;

use Pterodactyl\Models\Server;

/** Files of one server: which are closed, how they are read, and how one is changed without losing what was there. */
final class Files
{
    /** The largest file that is read whole and changed. */
    public const int WHOLE = 512 * 1024;

    /** Larger ones are not even read in part: the panel itself stops there. */
    private const int LARGEST = 4 * 1024 * 1024;

    /** So much text goes out with one step. */
    public const int PIECE = 40_000;

    /** Never opened, moved or changed, whoever asks: keys, and lists of players with their addresses. */
    private const array NEVER = ['.env*', '*.pem', '*.key', '*.jks', '*.p12', '*.pfx', 'id_rsa*', 'id_ed25519*', 'id_ecdsa*', 'id_dsa*', '*.ppk', 'banned-ips.json', 'usercache.json', '.htpasswd', '.netrc', '.git-credentials', '*.secret', '*secret*', '*password*', '*passwd*', '*credential*', 'token.*', 'tokens.*', '*token.txt', '*.kdbx', '*.asc', '*.gpg'];

    /** Not text, so nothing in them could be covered. */
    private const array BINARY = ['*.jar', '*.zip', '*.gz', '*.tar', '*.tgz', '*.rar', '*.7z', '*.db', '*.sqlite*', '*.mca', '*.dat', '*.dat_old', '*.nbt', '*.png', '*.jpg', '*.jpeg', '*.gif', '*.webp', '*.ogg', '*.exe', '*.so', '*.dll', '*.class', '*.pak', '*.sav', '*.bin'];

    private readonly Hidden $hidden;

    public function __construct(private readonly Work $work)
    {
        $this->hidden = Hidden::of($work->server());
    }

    public static function path(string $given): string
    {
        // A backslash or a sign that cannot be seen is no part of a name here; Windows servers use the slash as well.
        if (preg_match('~[\p{C}\\\\]~u', $given) !== 0 || strlen($given) > 1000) {
            throw new No('This path cannot be used.');
        }

        return Path::clean($given);
    }

    public function closed(string $path, bool $folder = false): bool
    {
        $parts = $path === '' ? [] : explode('/', $path);
        // A folder that begins with a dot holds what programs keep for themselves: .ssh, .git, .config.
        foreach ($parts as $n => $part) {
            if (($n < count($parts) - 1 || $folder) && str_starts_with($part, '.')) {
                return true;
            }
            if (Path::any($part, self::NEVER)) {
                return true;
            }
        }

        return $this->hidden->has($path, $folder) || Path::any($path, (array) Rules::get('patterns')) || Path::any(Path::name($path), (array) Rules::get('patterns'));
    }

    /** Whether the owner closed something by its place inside this folder. In another place it would be open. */
    public function guards(string $folder): bool
    {
        return array_any((array) Rules::get('patterns'), fn (string $one): bool => Path::leads($folder, $one));
    }

    /** The path, if it is open. Closed and missing sound the same. */
    public function open(string $given, bool $folder = false): string
    {
        $path = self::path($given);
        if ($path === '' && ! $folder) {
            throw new No('A path is missing.');
        }
        if ($this->closed($path, $folder)) {
            throw new No('This file is closed for AI programs, or it is not there.');
        }

        return $path;
    }

    /** @return array<string, array{file: bool, link: bool, size: int, changed: string}> */
    public function in(string $folder): array
    {
        $all = [];
        foreach ($this->work->inside->client($this->work->server(), 'GET', '/files/list', query: ['directory' => "/$folder"])['data'] ?? [] as $one) {
            $one = $one['attributes'] ?? $one;
            $all[(string) $one['name']] = ['file' => (bool) $one['is_file'], 'link' => (bool) $one['is_symlink'], 'size' => (int) $one['size'], 'changed' => (string) ($one['modified_at'] ?? '')];
        }

        return $all;
    }

    /** What stands at a path, or null. A link is refused on the way there: it could lead to a file that is closed. */
    public function find(string $path): ?array
    {
        $parts = explode('/', $path);
        $folder = '';
        foreach ($parts as $n => $part) {
            try {
                $one = $this->in($folder)[$part] ?? null;
            } catch (No $no) {
                // "Too many requests" is not "not there": a file would be taken for new, and written over without a copy.
                if (! $no->gone) {
                    throw $no;
                }

                return null;
            }
            if ($one === null) {
                return null;
            }
            if ($one['link']) {
                throw new No('This path leads over a link. Links are closed for AI programs.');
            }
            if ($n === count($parts) - 1) {
                return $one;
            }
            if ($one['file']) {
                return null;
            }
            $folder = ltrim("$folder/$part", '/');
        }

        return null;
    }

    /** The bytes of a text file as they are. They never leave the panel like this. */
    public function bytes(string $path, bool $change = false): string
    {
        $one = $this->find($path);
        if ($one === null || ! $one['file']) {
            throw new No('This file is closed for AI programs, or it is not there.');
        }
        if (Path::any(Path::name($path), self::BINARY)) {
            throw new No('This is not a text file.');
        }
        if ($one['size'] > ($change ? self::WHOLE : self::LARGEST)) {
            throw new No($change ? 'This file is too large to be changed here. The most is 512 KB.' : 'This file is too large to be read here. The most is 4 MB. For a log, read_console shows the newest lines.');
        }
        $text = $this->work->inside->text($this->work->server(), '/files/contents', ['file' => "/$path"]);
        if (str_contains(substr($text, 0, 8192), "\0")) {
            throw new No('This is not a text file.');
        }

        return $text;
    }

    /** The text with everything secret covered. Line 12 of it is line 12 of the file. */
    public function covered(string $bytes): string
    {
        return $this->work->clean($bytes);
    }

    /**
     * Writes a new text and keeps the old one for the way back.
     *
     * @return array<string, mixed> the way back
     */
    public function write(string $path, string $new, ?string $old): array
    {
        if (strlen($new) > self::WHOLE) {
            throw new No('The new text is too large. The most is 512 KB.');
        }
        if (Path::any(Path::name($path), self::BINARY)) {
            throw new No('Only text can be written.');
        }
        // Somebody may have saved it since it was read.
        if ($old !== null && $this->work->inside->text($this->work->server(), '/files/contents', ['file' => "/$path"]) !== $old) {
            throw new No('Somebody changed this file a moment ago. Read it again.', 'failed');
        }
        $this->work->inside->client($this->work->server(), 'POST', '/files/write', $new, ['file' => "/$path"]);

        return ['do' => 'file', 'path' => $path, 'old' => $old === null ? null : base64_encode($old), 'new' => hash('sha256', $new)];
    }

    /**
     * Puts the lines of others under their covers back. A covered place may only stay in a line that is left exactly as it was shown;
     * whoever wants to change such a line writes the whole new value, without ever having read the old one.
     *
     * @param  list<string>  $given
     * @return list<string>
     */
    private function uncover(array $given, string $bytes): array
    {
        if (! array_any($given, fn (string $line): bool => preg_match(Cleaner::MARK, $line) === 1)) {
            return $given;
        }
        $shown = explode("\n", $this->covered($bytes));
        $real = self::lines($bytes)[0];
        $lines = [];
        foreach ($shown as $n => $line) {
            preg_match(Cleaner::MARK, $line) === 1 && $lines[$line][] = $real[$n] ?? '';
        }

        return array_map(function (string $line) use ($lines): string {
            if (preg_match(Cleaner::MARK, $line) !== 1) {
                return $line;
            }
            $found = array_unique($lines[$line] ?? []);

            return count($found) === 1 ? $found[0] : throw new No('A line with a covered value, such as [password 1], may only stay exactly as it was shown. To change it, write the whole line with the new value.');
        }, $given);
    }

    /** @return array{list<string>, list<string>} the lines, and how each of them ends */
    private static function lines(string $bytes): array
    {
        $parts = preg_split('~(\r\n|\n|\r)~', $bytes, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [''];
        $lines = $ends = [];
        for ($n = 0; $n < count($parts); $n += 2) {
            $lines[] = $parts[$n];
            $ends[] = $parts[$n + 1] ?? '';
        }

        return [$lines, $ends];
    }

    /** The whole file with a new text, in the way the old one ends its lines. */
    public function whole(string $given, ?string $bytes): string
    {
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $given));
        if ($bytes === null) {
            if (preg_match(Cleaner::MARK, $given) === 1) {
                throw new No('This text has covered places such as [password 1] in it. Write real values, or copy the file with manage_files.');
            }

            return implode("\n", $lines);
        }

        return implode(self::ending($bytes), $this->uncover($lines, $bytes));
    }

    /** The file with one place changed. Everything around it keeps its bytes. */
    public function part(string $old, string $new, string $bytes): string
    {
        $old = str_replace(["\r\n", "\r"], "\n", $old);
        $new = str_replace(["\r\n", "\r"], "\n", $new);
        $shown = $this->covered($bytes);
        $count = $old === '' ? 0 : substr_count($shown, $old);
        if ($count !== 1) {
            throw new No($count === 0 ? 'The old text does not stand in the file like this. Read the file and take the text from there letter for letter.' : "The old text stands in the file $count times. Take more of the lines around it, so that it is there once.");
        }
        $at = (int) strpos($shown, $old);
        $first = substr_count($shown, "\n", 0, $at);
        $last = $first + substr_count($old, "\n");
        $all = explode("\n", $shown);
        $begin = $at - strlen(implode("\n", array_slice($all, 0, $first))) - ($first > 0 ? 1 : 0);
        $block = implode("\n", array_slice($all, $first, $last - $first + 1));
        $put = $this->uncover(explode("\n", substr_replace($block, $new, $begin, strlen($old))), $bytes);
        [$lines, $ends] = self::lines($bytes);
        $eol = self::ending($bytes);
        $text = '';
        foreach ($lines as $n => $line) {
            if ($n < $first || $n > $last) {
                $text .= $line.$ends[$n];
            } elseif ($n === $first) {
                $text .= implode($eol, $put).$ends[$last];
            }
        }

        return $text;
    }

    private static function ending(string $bytes): string
    {
        return substr_count($bytes, "\r\n") * 2 > substr_count($bytes, "\n") ? "\r\n" : "\n";
    }

    /** A fingerprint of what lies at a path right now: of a text its bytes, of everything else what the list says about it. */
    public static function mark(Inside $inside, Server $server, string $path): string
    {
        $above = str_contains($path, '/') ? substr($path, 0, (int) strrpos($path, '/')) : '';
        $all = array_map(fn (array $one): array => $one['attributes'] ?? $one, $inside->client($server, 'GET', '/files/list', query: ['directory' => "/$above"])['data'] ?? []);
        $one = array_column($all, null, 'name')[Path::name($path)] ?? null;
        if ($one === null) {
            return "$path: nothing";
        }
        if ($one['is_file'] && ! $one['is_symlink'] && (int) $one['size'] <= self::WHOLE) {
            try {
                return "$path: ".hash('sha256', $inside->text($server, '/files/contents', ['file' => "/$path"]));
            } catch (No) {
                // Not to be read as a text, so what the list says has to do.
            }
        }

        return "$path: $one[size] ".($one['modified_at'] ?? '');
    }
}
