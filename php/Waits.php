<?php

declare(strict_types=1);

namespace AiAccess;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

/** The door asks for a press. Nothing of this step has gone out yet. */
final class Waits extends RuntimeException implements ShouldntReport {}
