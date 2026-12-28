<?php

declare(strict_types=1);

namespace AiAccess;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

/** Why a step was not done, in plain English for the program. It never says more than the person could find out alone. */
final class No extends RuntimeException implements ShouldntReport
{
    /**
     * @param  string  $state  how the step ends in the list: refused by a rule, failed, or stopped
     * @param  bool  $gone  the panel answered that there is no such thing; every other no says nothing about that
     */
    public function __construct(string $why, public readonly string $state = 'refused', public readonly bool $gone = false)
    {
        parent::__construct($why);
    }

    public static function server(): self
    {
        return new self('There is no server with this id in this connection. Use list_servers to see which ones there are.');
    }
}
