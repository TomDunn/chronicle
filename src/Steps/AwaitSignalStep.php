<?php

declare(strict_types=1);

namespace Faest\Chronicle\Steps;

use Faest\Chronicle\Enums\EntryType;

final class AwaitSignalStep extends Step
{
    public function __construct(
        string $stepKey,
        public string $signalName,
        ?string $description = null,
    ) {
        parent::__construct($stepKey, EntryType::SignalWait, $description);
    }
}
