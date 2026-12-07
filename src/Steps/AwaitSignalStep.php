<?php

declare(strict_types=1);

namespace Faest\Chronicle\Steps;

use DateTimeImmutable;
use DateTimeInterface;
use Faest\Chronicle\Enums\EntryType;

final class AwaitSignalStep extends Step
{
    public readonly ?DateTimeImmutable $deadline;

    public function __construct(
        string $stepKey,
        public string $signalName,
        ?string $description = null,
        ?DateTimeInterface $deadline = null,
    ) {
        parent::__construct($stepKey, EntryType::SignalWait, $description);
        $this->deadline = $deadline === null ? null : DateTimeImmutable::createFromInterface($deadline);
    }
}
