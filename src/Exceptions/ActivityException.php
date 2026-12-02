<?php

declare(strict_types=1);

namespace Chronicle\Process\Exceptions;

use RuntimeException;
use Throwable;

final class ActivityException extends RuntimeException implements ChronicleException
{
    private bool $retryable = false;

    public static function activityError(string|int $instanceId, string $entryKey, Throwable $e, bool $retryable = false): self
    {
        $e = new self("Exception caught while running activity \"{$entryKey}\" in instance {$instanceId}", previous: $e);
        $e->retryable = $retryable;

        return $e;
    }

    public static function serializationError(string|int $instanceId, string $stepKey, Throwable $e): self
    {
        $e = new self("Serialization error on step [{$stepKey}]", previous: $e);
        $e->retryable = false;

        return $e;
    }

    public static function persistanceError(string|int $instanceId, string $stepKey, Throwable $e): self
    {
        $e = new self("Failed to write journal entry for activity [{$stepKey}]", previous: $e);
        $e->retryable = true;

        return $e;
    }

    public function isRetryable(): bool
    {
        return $this->retryable;
    }
}
