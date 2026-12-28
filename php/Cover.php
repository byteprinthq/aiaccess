<?php

declare(strict_types=1);

namespace AiAccess;

use Closure;

/** Goes through an answer of the panel and covers what no program has to see: by the name of a field, and by what stands in it. */
final class Cover
{
    private const string NAMES = '~pass(?:word|wd|phrase)?$|pwd$|secret|token|api_?key|private_?key|^key$|credential|webhook|authorization|cookie|^totp|^sid$~i';

    /** Fields with such a name that hold no secret. */
    private const array PLAIN = ['key', 'keys', 'token_name', 'has_password', 'secret_there'];

    /**
     * @param  array<array-key, mixed>  $data
     * @param  Closure(string): string  $clean
     * @param  list<string>  $raw  fields that are handed back to the panel later and have to stay as they are
     * @return array<array-key, mixed>
     */
    public static function over(array $data, Closure $clean, array $raw = []): array
    {
        // The name of a setting stands beside its value: {"env_variable": "RCON_PASSWORD", "server_value": "x"}, {"key": "rcon.password", "value": "x"}
        $named = '';
        foreach (['env_variable', 'key', 'name', 'id'] as $field) {
            $named .= is_string($data[$field] ?? null) ? ' '.$data[$field] : '';
        }
        $secret = ($data['secret'] ?? false) === true || ($named !== '' && preg_match('~pass|pwd|secret|token|api.?key|gslt|webhook|auth.?key|license.?key~i', $named) === 1);
        foreach ($data as $field => $value) {
            if (is_array($value)) {
                $data[$field] = self::over($value, $clean, $raw);
            } elseif (is_string($value) && strlen($value) > 2 && ! in_array($field, $raw, true)) {
                $hide = ! is_int($field) && ! in_array($field, self::PLAIN, true) && preg_match(self::NAMES, $field) === 1
                    || $secret && in_array($field, ['server_value', 'value', 'default_value', 'before', 'after', 'default'], true);
                $data[$field] = $hide ? '[covered]' : $clean($value);
            }
        }

        return $data;
    }
}
