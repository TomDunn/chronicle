<?php

declare(strict_types=1);

namespace Chronicle\Process\Exceptions;

use Chronicle\Process\Steps\Step;
use RuntimeException;

final class InvalidStepException extends RuntimeException implements ChronicleException
{
    use NonRetryable;

    public static function notAStep(string|int $instanceId): self
    {
        return new self("Process instance [{$instanceId}] yielded something other than a step!");
    }

    public static function unknownStep(string|int $instanceId, mixed $step): self
    {
        $step = $step::class;

        return new self("Process instance [{$instanceId}] yielded something other than a step! {$step}");
    }

    public static function invalidRetryPolicy(string|int $instanceId, Step $step, string $reason): self
    {
        return new self("Process instance [{$instanceId}] on step [{$step->stepKey}] has an invalid retry policy: [{$reason}]");
    }
}
