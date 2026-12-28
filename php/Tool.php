<?php

declare(strict_types=1);

namespace AiAccess;

use Closure;

/** One thing an AI program can ask for. */
final readonly class Tool
{
    /**
     * @param  string  $about  what the program reads: what it does, when to use it, what it needs
     * @param  array<string, array<string, mixed>>  $takes  the fields, as JSON Schema
     * @param  list<string>  $needs  fields that must be there
     * @param  Closure(Work): Done  $does
     * @param  (Closure(Work): string)|null  $mark  a fingerprint of what the step is about, so that a press only counts for that
     * @param  list<string>  $also  further groups that have to be open too, for a step that does the work of several
     * @param  (Closure(Work): string)|null  $says  one line for the list of steps
     */
    public function __construct(
        public string $name,
        public string $level,
        public string $group,
        public string $about,
        public array $takes,
        public array $needs,
        public Closure $does,
        public bool $server = true,
        public bool $reads = false,
        public ?Closure $says = null,
        public bool $quiet = false,
        public bool $locks = false,
        public ?string $title = null,
        public array $also = [],
        public ?Closure $mark = null,
    ) {}

    /** Whether this connection may take such a step at all. */
    public function open(Gate $gate): bool
    {
        return $gate->open($this->level, $this->group) && array_all($this->also, fn (string $group): bool => $gate->open('look', $group));
    }

    public function titled(): string
    {
        $said = $this->title ?? (string) trans("ext-aiaccess::tools.$this->name");

        return str_contains($said, '::') ? $this->name : $said;
    }

    /** @return array<string, mixed> as the protocol wants it */
    public function shown(): array
    {
        $fields = ($this->server ? ['server' => ['type' => 'string', 'description' => 'The id of the server, as list_servers gives it.']] : []) + $this->takes;
        $needs = [...($this->server ? ['server'] : []), ...$this->needs];

        return [
            'name' => $this->name,
            'title' => $this->title ?? (string) trans("ext-aiaccess::tools.$this->name", [], 'en'),
            'description' => $this->about,
            'inputSchema' => ['type' => 'object', 'properties' => $fields === [] ? (object) [] : $fields, 'additionalProperties' => false] + ($needs === [] ? [] : ['required' => $needs]),
            'annotations' => ['readOnlyHint' => $this->reads, 'destructiveHint' => ! $this->reads, 'idempotentHint' => $this->reads, 'openWorldHint' => false],
        ];
    }

    /**
     * Holds what came against the fields. Whatever is not described is refused, so nothing slips through to the panel unseen.
     *
     * @param  array<array-key, mixed>  $given
     * @return array<string, mixed>
     */
    public function check(array $given): array
    {
        $fields = ($this->server ? ['server' => ['type' => 'string']] : []) + $this->takes;
        foreach ([...($this->server ? ['server'] : []), ...$this->needs] as $need) {
            if (! array_key_exists($need, $given)) {
                throw new No("The field \"$need\" is missing.");
            }
        }
        foreach ($given as $name => $value) {
            if (! isset($fields[$name])) {
                throw new No('There is no field "'.Say::name((string) $name).'". There are: '.implode(', ', array_keys($fields)).'.');
            }
            self::fits((string) $name, $value, $fields[$name]);
        }

        return $given;
    }

    /** @param array<string, mixed> $rule */
    private static function fits(string $name, mixed $value, array $rule): void
    {
        $right = match ($rule['type']) {
            'string' => is_string($value) && mb_check_encoding($value, 'UTF-8') && ! str_contains($value, "\0"),
            'integer' => is_int($value),
            'number' => is_int($value) || is_float($value),
            'boolean' => is_bool($value),
            'array' => is_array($value) && array_is_list($value),
            'object' => is_array($value) && ($value === [] || ! array_is_list($value)),
            default => is_scalar($value),
        };
        if (! $right) {
            throw new No("The field \"$name\" has to be of the type ".implode(' or ', (array) $rule['type']).'.');
        }
        if (isset($rule['enum']) && ! in_array($value, $rule['enum'], true)) {
            throw new No("The field \"$name\" has to be one of: ".implode(', ', $rule['enum']).'.');
        }
        if (is_string($value) && strlen($value) > ($rule['maxLength'] ?? 2000) * 4 || is_string($value) && mb_strlen($value) > ($rule['maxLength'] ?? 2000)) {
            throw new No("The field \"$name\" is too long.");
        }
        if ((is_int($value) || is_float($value)) && ($value < ($rule['minimum'] ?? -1.0e15) || $value > ($rule['maximum'] ?? 1.0e15))) {
            throw new No("The field \"$name\" has to be between ".($rule['minimum'] ?? 'any').' and '.($rule['maximum'] ?? 'any').'.');
        }
        if ($rule['type'] === 'array') {
            if (count($value) > ($rule['maxItems'] ?? 100) || count($value) < ($rule['minItems'] ?? 0)) {
                throw new No("The field \"$name\" has too many or too few entries.");
            }
            foreach ($value as $one) {
                isset($rule['items']) && self::fits($name, $one, $rule['items']);
            }
        }
        if ($rule['type'] === 'object') {
            if (count($value) > 100) {
                throw new No("The field \"$name\" has too many entries.");
            }
            foreach ($rule['required'] ?? [] as $need) {
                if (! array_key_exists($need, $value)) {
                    throw new No("In \"$name\" the field \"$need\" is missing.");
                }
            }
            foreach ($value as $key => $one) {
                if (isset($rule['properties'][$key])) {
                    self::fits("$name.$key", $one, $rule['properties'][$key]);
                } elseif (! is_array($rule['additionalProperties'] ?? null)) {
                    throw new No("In \"$name\" there is no field \"".Say::name((string) $key).'".');
                } else {
                    self::fits("$name.".Say::name((string) $key), $one, $rule['additionalProperties']);
                }
            }
        }
    }
}
