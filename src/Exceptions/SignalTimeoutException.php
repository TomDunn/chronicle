<?php

declare(strict_types=1);

namespace Faest\Chronicle\Exceptions;

use DateTimeInterface;
use RuntimeException;

final class SignalTimeoutException extends RuntimeException implements ChronicleException
{
    use NonRetryable;

    public static function signalTimeout(string|int $instanceId, string $stepKey, DateTimeInterface $deadline): self
    {
        $formattedDeadline = $deadline->format('Y-m-d\TH:i:s.uP');

        return new self(
            "Process instance [{$instanceId}] await signal step [{$stepKey}] missed its deadline [{$formattedDeadline}]",
        );
    }
}
