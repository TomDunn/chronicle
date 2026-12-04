<?php

declare(strict_types=1);

namespace Faest\Chronicle\Contracts;

interface HasRetryStatus
{
    public function isRetryable(): bool;
}
