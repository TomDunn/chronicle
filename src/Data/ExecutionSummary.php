<?php

declare(strict_types=1);

namespace Faest\Chronicle\Data;

use Faest\Chronicle\Enums\ExecutionOutcome;
use Throwable;

final readonly class ExecutionSummary
{
    public function __construct(
        public string $instanceId,
        public ExecutionOutcome $outcome,
        public mixed $result = null,
        public ?Throwable $error = null,
    ) {}
}
