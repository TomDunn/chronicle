<?php

declare(strict_types=1);

namespace Faest\Chronicle\Steps;

use Faest\Chronicle\Enums\EntryType;

abstract class Step
{
    public function __construct(
        public string $stepKey,
        public EntryType $entryType,
        public ?string $description = null,
    ) {}
}
