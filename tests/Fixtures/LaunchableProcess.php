<?php

declare(strict_types=1);

namespace Faest\Chronicle\Tests\Fixtures;

use Faest\Chronicle\Contracts\Payload;
use Faest\Chronicle\Contracts\Process;
use Faest\Chronicle\Data\ArrayPayload;
use Faest\Chronicle\Steps;
use Generator;

/**
 * @implements Process<ArrayPayload>
 */
final class LaunchableProcess implements Process
{
    public static function getProcessType(): string
    {
        return 'launchable';
    }

    /**
     * @param  ArrayPayload  $launchPayload
     */
    public function run(Payload $launchPayload, Steps $steps): Generator
    {
        return null;
    }
}
