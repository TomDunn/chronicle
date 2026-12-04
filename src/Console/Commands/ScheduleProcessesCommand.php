<?php

declare(strict_types=1);

namespace Faest\Chronicle\Console\Commands;

use Faest\Chronicle\Scheduler;
use Illuminate\Console\Command;

final class ScheduleProcessesCommand extends Command
{
    protected $signature = 'chronicle:schedule';

    protected $description = 'Run the Chronicle scheduler in the foreground';

    public function handle(Scheduler $scheduler): int
    {
        $this->info('Chronicle scheduler is running. Press Ctrl+C to stop.');

        $scheduler->run();

        return self::SUCCESS;
    }
}
