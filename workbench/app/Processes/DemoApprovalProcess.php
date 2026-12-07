<?php

declare(strict_types=1);

namespace Workbench\App\Processes;

use Faest\Chronicle\Contracts\Payload;
use Faest\Chronicle\Contracts\Process;
use Faest\Chronicle\Steps;
use Generator;

/** @implements Process<Payload> */
final class DemoApprovalProcess implements Process
{
    public static function getProcessType(): string
    {
        return 'demo-approval';
    }

    public function run(Payload $launchPayload, Steps $steps): Generator
    {
        $request = yield $steps->activity('prepare-request', fn (): array => [
            'request_id' => $launchPayload->jsonSerialize()['request_id'] ?? 'demo',
        ], description: 'Prepare the demo request');

        $signal = yield $steps->awaitSignal('review-request', 'approval-submitted', description: 'Wait for a decision');

        return [
            'request_id' => $request['request_id'],
            'decision' => $signal?->payload?->jsonSerialize()['decision'] ?? null,
        ];
    }
}
