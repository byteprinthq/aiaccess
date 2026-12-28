<?php

declare(strict_types=1);

namespace AiAccess;

/** What the door says to one change. */
enum Verdict
{
    case Go;
    case Press;
    /** It could open a shell, where one line can do everything. A press, too, but the usual lasting permission does not cover it. */
    case Shell;
    case NeverHere;
    case NeverAgreement;
    case NeverPower;

    /** What counts when several things happen in one. */
    public static function worst(self ...$all): self
    {
        return array_find([self::Shell, self::Press], fn (self $one): bool => in_array($one, $all, true)) ?? self::Go;
    }

    public function never(): ?string
    {
        return match ($this) {
            self::NeverHere => 'AI programs do not do this in the panel.',
            self::NeverAgreement => 'This has to do with an agreement with the maker of the game. Only the person can accept it, in the panel: it asks them when they start the server, or they change it there themselves. Tell them so.',
            self::NeverPower => 'A program makes no administrators, sets no passwords and does not change administrators.',
            default => null,
        };
    }
}
