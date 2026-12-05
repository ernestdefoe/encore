<?php

declare(strict_types=1);

namespace ErnestDefoe\Almanac\Console;

use ErnestDefoe\Almanac\Run;
use ErnestDefoe\Almanac\Runner;
use Flarum\Console\AbstractCommand;

/** `almanac:run`: posts every schedule slot that has come due. The scheduler runs it every minute. */
class RunSchedulesCommand extends AbstractCommand
{
    public function __construct(private readonly Runner $runner)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('almanac:run')->setDescription('Post the scheduled discussions that are due.');
    }

    protected function fire(): int
    {
        $runs = $this->runner->tick();

        foreach ($runs as $run) {
            $this->info(sprintf(
                'Almanac: schedule %d slot %s %s%s',
                $run->schedule_id,
                $run->slot_key,
                $run->status,
                $run->status === Run::POSTED ? ' (discussion '.$run->discussion_id.')' : ': '.$run->message
            ));
        }

        return 0;
    }
}
