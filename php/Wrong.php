<?php

declare(strict_types=1);

namespace AiAccess;

/** An error of the protocol, with its number. */
final readonly class Wrong
{
    /** @param array<string, mixed>|null $data */
    public function __construct(public int $code, private string $words, public ?array $data = null) {}

    public function getMessage(): string
    {
        return $this->words;
    }
}
