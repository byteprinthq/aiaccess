<?php

declare(strict_types=1);

namespace AiAccess;

/** What came out of a step, and the way back if there is one. */
final readonly class Done
{
    /** @param array<string, mixed>|null $back */
    public function __construct(public string $text, public ?array $back = null) {}

    /** @param array<array-key, mixed> $data */
    public static function data(array $data, ?array $back = null): self
    {
        return new self(Say::json($data), $back);
    }
}
