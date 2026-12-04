<?php

declare(strict_types=1);

namespace Faest\Chronicle\Exceptions;

trait NonRetryable
{
    public function isRetryable(): bool
    {
        return false;
    }
}
