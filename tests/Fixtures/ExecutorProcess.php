<?php

declare(strict_types=1);

namespace Faest\Chronicle\Tests\Fixtures;

use Closure;
use Faest\Chronicle\Contracts\Payload;
use Faest\Chronicle\Contracts\Process;
use Faest\Chronicle\Steps;

/**
 * @implements Process<Payload>
 */
final class ExecutorProcess implements Process
{
    /**
     * @param  Closure(Payload): mixed  $handler
     */
    public function __construct(private Closure $handler) {}

    public static function getProcessType(): string
    {
        return 'executor-test';
    }

    public function run(Payload $launchPayload, Steps $steps): mixed
    {
        return ($this->handler)($launchPayload);
    }
}
