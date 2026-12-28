<?php

declare(strict_types=1);

namespace AiAccess;

use Illuminate\Console\Command;

/** Puts away what is over: steps after their days, codes and tokens nobody can use, programs nobody signed in with. */
final class TidyCommand extends Command
{
    protected $signature = 'aiaccess:tidy';

    protected $description = 'Deletes old steps, codes and tokens of AI access';

    public function handle(): int
    {
        self::tidy();

        return self::SUCCESS;
    }

    public static function tidy(): void
    {
        Step::query()->where('state', 'waiting')->where('waits_until', '<', now())->update(['state' => 'expired', 'asked' => null, 'ended_at' => now()]);
        Step::query()->where('state', 'running')->where('updated_at', '<', now()->subSeconds(Step::LOST))->update(['state' => 'failed', 'asked' => null, 'ended_at' => now()]);
        Step::query()->where('state', 'undoing')->where('updated_at', '<', now()->subSeconds(Step::LOST))->update(['state' => 'done']);
        do {
            $gone = Step::query()->where('created_at', '<', now()->subDays(Rules::number('keep')))->limit(1000)->delete();
        } while ($gone === 1000);
        Token::query()->where('ends_at', '<', now()->subDay())->delete();
        Connection::query()->where('state', 'asked')->where('created_at', '<', now()->subHour())->delete();
        Connection::query()->where('state', 'open')->where('ends_at', '<', now())->update(['state' => 'ended', 'why' => 'time']);
        Connection::query()->where('state', 'ended')->where('updated_at', '<', now()->subDays(Rules::number('keep')))->whereNotExists(fn ($query) => $query->from('aiax_steps')->whereColumn('aiax_steps.connection_id', 'aiax_connections.id'))->delete();
        Program::query()->where('updated_at', '<', now()->subDay())->whereNotExists(fn ($query) => $query->from('aiax_connections')->whereColumn('aiax_connections.program_id', 'aiax_programs.id'))->delete();
    }

    public static function waits(): bool
    {
        return rescue(fn (): bool => Connection::query()->exists() || Program::query()->exists(), false);
    }
}
