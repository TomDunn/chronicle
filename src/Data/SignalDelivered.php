<?php

declare(strict_types=1);

namespace Faest\Chronicle\Data;

use Faest\Chronicle\Enums\SignalDeliveryOutcome;

final readonly class SignalDelivered
{
    public function __construct(
        public ProcessHandle $processHandle,
        public SignalDeliveryOutcome $signalDeliveryOutcome,
        public ?ExecutionSummary $executionSummary = null,
    ) {
        //
    }
}
