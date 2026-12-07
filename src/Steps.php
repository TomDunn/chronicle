<?php

declare(strict_types=1);

namespace Faest\Chronicle;

use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use Faest\Chronicle\Steps\ActivityStep;
use Faest\Chronicle\Steps\AwaitSignalStep;
use Faest\Chronicle\Steps\WaitUntilStep;
use Illuminate\Support\Str;

final class Steps
{
    /**
     * @param  Closure(): mixed  $callback
     */
    public static function activity(
        string $stepKey,
        Closure $callback,
        ?string $description = null,
    ): ActivityStep {
        return new ActivityStep($stepKey, $callback, $description);
    }

    public static function now(
        string $stepKey,
        ?string $description = null,
    ): ActivityStep {
        return new ActivityStep($stepKey, fn () => now(), $description ?? 'Get timestamp');
    }

    public static function uuid(
        string $stepKey,
        ?string $description = null,
    ): ActivityStep {
        return new ActivityStep($stepKey, fn () => Str::uuid(), $description ?? 'Get a uuid');
    }

    public static function waitUntil(
        string $stepKey,
        DateTimeInterface $until,
        ?string $description = null,
    ): WaitUntilStep {
        return new WaitUntilStep(
            $stepKey,
            DateTimeImmutable::createFromInterface($until),
            $description,
        );
    }

    public static function awaitSignal(
        string $stepKey,
        string $signalName,
        ?string $description = null,
        ?DateTimeInterface $deadline = null,
    ): AwaitSignalStep {
        return new AwaitSignalStep($stepKey, $signalName, $description, $deadline);
    }
}
