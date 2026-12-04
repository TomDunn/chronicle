<?php

declare(strict_types=1);

namespace Faest\Chronicle\Jobs;

use Faest\Chronicle\Executor;
use Faest\Chronicle\Models\ProcessInstance;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ExecuteProcess implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public ProcessInstance $instance,
    ) {
        //
    }

    public function handle(Executor $executor): void
    {
        $executor->execute($this->instance->toHandle());
    }
}
