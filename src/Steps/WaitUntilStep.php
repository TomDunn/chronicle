<?php

declare(strict_types=1);

namespace Faest\Chronicle\Steps;

use DateTimeImmutable;
use Faest\Chronicle\Enums\EntryType;

final class WaitUntilStep extends Step
{
    public function __construct(
        string $stepKey,
        public DateTimeImmutable $until,
        ?string $description = null,
    ) {
        parent::__construct($stepKey, EntryType::Wait, $description);
    }
}
