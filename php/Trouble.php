<?php

declare(strict_types=1);

namespace AiAccess;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/** A no that is expected: said in the language of the person, not written into the panel's own log. */
final class Trouble extends RuntimeException implements ShouldntReport
{
    /** @param array<string, string|int> $values */
    public function __construct(public readonly string $reason, array $values = [], public readonly int $status = 422)
    {
        parent::__construct(Rules::say($reason, $values));
    }

    public function render(): JsonResponse
    {
        return new JsonResponse(['errors' => [['code' => "aiaccess.$this->reason", 'status' => (string) $this->status, 'detail' => $this->getMessage()]]], $this->status);
    }
}
