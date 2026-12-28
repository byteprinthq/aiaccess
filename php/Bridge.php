<?php

declare(strict_types=1);

namespace AiAccess;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Services\Extensions\ExtensionRepository;
use Throwable;

/**
 * Tools of other extensions. An extension describes them in a file `ai.json` beside its `extension.json`; for some of ours the
 * description lies in resources/bridges here. A description only names addresses of that extension itself, and they are asked as the
 * person of the connection, so the extension checks its own rights as always. The form is written down in the README.
 */
final class Bridge
{
    /** @return list<Tool> */
    public static function all(): array
    {
        $all = [];
        foreach (self::files() as $id => $file) {
            try {
                $said = json_decode((string) file_get_contents($file), true, 24, JSON_THROW_ON_ERROR);
                foreach (array_slice((array) ($said['tools'] ?? []), 0, 20) as $one) {
                    $all[] = self::tool($id, $one);
                }
            } catch (Throwable $problem) {
                // One wrong description must not take the others away.
                report($problem);
            }
        }

        return $all;
    }

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::files());
    }

    /** @return array<string, string> */
    private static function files(): array
    {
        $files = [];
        foreach (app(ExtensionRepository::class)->enabled() as $id => $extension) {
            if ($id === 'aiaccess') {
                continue;
            }
            $own = $extension->path('ai.json');
            $ours = __DIR__."/../resources/bridges/$id.json";
            if (is_file($own) && filesize($own) < 200_000) {
                $files[(string) $id] = $own;
            } elseif (preg_match('~^[a-z][a-z0-9-]*$~D', (string) $id) === 1 && is_file($ours)) {
                $files[(string) $id] = $ours;
            }
        }
        ksort($files);

        return $files;
    }

    /** @param array<string, mixed> $one */
    private static function tool(string $id, array $one): Tool
    {
        $prefix = str_replace('-', '_', $id).'_';
        $name = (string) ($one['name'] ?? '');
        $level = (string) ($one['level'] ?? '');
        $method = strtoupper((string) ($one['method'] ?? 'GET'));
        $path = (string) ($one['path'] ?? '');
        $changes = $method !== 'GET' && ! ($one['reads'] ?? false);
        // The panel level stays with this extension, and whatever changes something is more than looking.
        if (! str_starts_with($name, $prefix) || preg_match('~^[a-z0-9_]{3,60}$~D', $name) !== 1 || ! in_array($level, ['look', 'work', 'everything'], true) || ($changes && $level === 'look')
            || ! in_array($method, ['GET', 'POST', 'PUT', 'DELETE'], true) || ! self::isPath($path) || trim((string) ($one['description'] ?? '')) === '') {
            throw new No("ai.json of $id: the tool \"$name\" is not described right.", 'failed');
        }
        $also = array_values((array) ($one['groups'] ?? []));
        if (array_diff($also, array_keys(Level::GROUPS)) !== []) {
            throw new No("ai.json of $id: the tool \"$name\" names a group that is not there.", 'failed');
        }
        $takes = array_map(fn (array $rule): array => $rule + ['type' => 'string'], (array) ($one['input'] ?? []));

        return new Tool($name, $level, $level === 'look' ? 'look' : 'extensions', (string) $one['description'], $takes, array_values((array) ($one['required'] ?? [])),
            fn (Work $at): Done => self::run($id, $one, $method, $path, $at), reads: ! $changes,
            says: fn (Work $at): string => implode(' ', array_map(fn (mixed $value): string => is_scalar($value) ? (string) $value : (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), array_intersect_key($at->asked, array_flip((array) ($one['about'] ?? array_keys($takes)))))),
            title: self::title($one), also: $also);
    }

    /**
     * The fingerprint of a whole file tells more than it seems: whoever knows everything in it but a short password can try all of them against it,
     * far away from here. So a program gets a number that stands for it, for this connection and for a day.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private static function prints(array $data, Work $at, bool $out): array
    {
        $place = 'aiax:print:'.$at->gate->connection->id.':';
        foreach ($data as $field => $value) {
            if (is_array($value)) {
                $data[$field] = $out ? self::prints($value, $at, $out) : $value;
            } elseif ($field === 'hash' && is_string($value) && $value !== '') {
                if ($out) {
                    $data[$field] = substr(hash_hmac('sha256', $value, $place.config('app.key')), 0, 32);
                    Cache::put($place.$data[$field], $value, 86400);
                } else {
                    // One that nobody was given is like one that does not fit any more.
                    $data[$field] = (string) Cache::get($place.Say::name($value), str_repeat('0', 64));
                }
            }
        }

        return $data;
    }

    private static function plain(mixed $value): string
    {
        return is_bool($value) ? ($value ? 'true' : 'false') : (is_scalar($value) ? (string) $value : (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** What was covered on the way out is no value on the way back in. */
    private static function uncovered(mixed $value): void
    {
        if (is_array($value)) {
            array_walk($value, self::uncovered(...));
        } elseif (is_string($value) && (str_contains($value, '[covered]') || preg_match(Cleaner::MARK, $value) === 1)) {
            throw new No('A covered value such as [password 1] cannot be written. Leave this field out, or give a real value.');
        }
    }

    /** @param array<string, mixed> $one */
    private static function title(array $one): string
    {
        $title = $one['title'] ?? $one['name'];

        $locale = app()->getLocale();

        return is_array($title) ? (string) ($title[$locale] ?? $title[str_starts_with($locale, 'zh') ? 'zh-Hans' : substr($locale, 0, 2)] ?? $title['en'] ?? $one['name']) : (string) $title;
    }

    private static function isPath(string $path): bool
    {
        return preg_match('~^/(?:[\w{}.-]+(?:/[\w{}.-]+)*)?$~D', $path) === 1 && ! str_contains($path, '..');
    }

    /** @param array<string, mixed> $one */
    private static function run(string $id, array $one, string $method, string $path, Work $at): Done
    {
        $asked = array_diff_key($at->asked, ['server' => 1]);
        foreach ((array) ($one['paths'] ?? []) as $field) {
            foreach ((array) ($asked[$field] ?? []) as $file) {
                // The same files are closed as for the tools of this extension.
                is_string($file) && $file !== '' && ! in_array($file, (array) ($one['no_paths'] ?? []), true) && $at->files()->open($file);
            }
        }
        $method === 'GET' || self::uncovered($asked);
        $asked = self::prints($asked, $at, false);
        $path = self::filled($path, $asked, $used);
        $asked = array_diff_key($asked, $used) + (array) ($one['fixed'] ?? []);
        $query = $method === 'GET' ? array_map(fn (mixed $value): mixed => is_bool($value) ? (int) $value : $value, $asked) : [];
        $said = $at->inside->extension($id, $at->server(), $method, $path, $method === 'GET' ? null : $asked, $query);
        $back = null;
        if (is_array($one['undo'] ?? null)) {
            $way = $one['undo'];
            try {
                $all = ['result' => $said, 'input' => $asked + $at->asked];
                if (isset($way['changed']) && self::from($all, (string) $way['changed'][0]) === self::from($all, (string) $way['changed'][1])) {
                    throw new No('Nothing changed.');
                }
                if (isset($way['look'])) {
                    $all['look'] = $at->inside->extension($id, $at->server(), 'GET', self::filled((string) $way['look']['path'], $all, $used), null, array_map(fn (string $where): mixed => self::from($all, trim($where, '{}')), (array) ($way['look']['query'] ?? [])));
                }
                $body = [];
                foreach ((array) ($way['body'] ?? []) as $field => $value) {
                    $body[$field] = is_string($value) && str_starts_with($value, '{') ? self::from($all, trim($value, '{}')) : $value;
                }
                $back = ['do' => 'extension', 'id' => $id, 'method' => strtoupper((string) ($way['method'] ?? 'POST')), 'path' => self::filled((string) $way['path'], $all, $used), 'body' => $body];
                if (! self::isPath($back['path'])) {
                    $back = null;
                }
            } catch (No) {
                $back = null;
            }
        }
        $said = self::prints(self::kept($said, (array) ($one['shows'] ?? [])), $at, true);
        $text = Say::json($at->covered($said, ['id', 'uuid', 'hash', ...array_map(strval(...), (array) ($one['raw'] ?? []))]));
        if (strlen($text) > Files::PIECE * 2) {
            $text = mb_strcut($text, 0, Files::PIECE * 2)."\n(cut here: ask for less, for example with a search or a page)";
        }

        return new Done(Say::others("the answer of the extension $id", $text).(isset($one['after']) ? "\n".$one['after'] : ''), $back);
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>|null  $used
     */
    private static function filled(string $path, array $values, ?array &$used): string
    {
        $used = [];

        return (string) preg_replace_callback('~\{([\w.]+)\}~', function (array $found) use ($values, &$used): string {
            $value = self::from($values, $found[1]);
            $used[explode('.', $found[1])[0]] = true;
            if (! is_scalar($value) || preg_match('~^[\w-][\w.-]{0,99}$~D', (string) $value) !== 1) {
                throw new No("The field \"$found[1]\" cannot be used like this.");
            }

            return (string) $value;
        }, $path);
    }

    /** @param array<string, mixed> $values */
    private static function from(array $values, string $where): mixed
    {
        foreach (explode('.', $where) as $part) {
            if (! is_array($values) || ! array_key_exists($part, $values)) {
                throw new No("The field \"$where\" is missing.");
            }
            $values = $values[$part];
        }

        return $values;
    }

    /**
     * Leaves out what a program does not need, such as pictures.
     *
     * @param  array<array-key, mixed>  $said
     * @param  list<string>  $shows  first-level fields that stay; empty for all
     * @return array<array-key, mixed>
     */
    private static function kept(array $said, array $shows): array
    {
        $said = $shows === [] ? $said : array_intersect_key($said, array_flip($shows));
        $drop = function (array $all) use (&$drop): array {
            foreach ($all as $field => $value) {
                if (in_array($field, ['icon', 'picture', 'avatar', 'head'], true) && ! is_int($field)) {
                    unset($all[$field]);
                } elseif (is_array($value)) {
                    $all[$field] = $drop($value);
                }
            }

            return $all;
        };

        return $drop($said);
    }
}
