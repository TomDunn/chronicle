<?php

declare(strict_types=1);

namespace Chronicle\Process\Steps;

use Chronicle\Process\Contracts\HasRetryStatus;
use Chronicle\Process\Data\ProcessHandle;
use Chronicle\Process\Enums\EntryType;
use Chronicle\Process\Exceptions\ActivityException;
use Closure;
use Throwable;

final class ActivityStep extends Step
{
    /**
     * @param  Closure(): mixed  $callback
     * @param  array<int>  $backOffs
     * @param  Closure(Throwable): bool  $when
     * @param  array<mixed>|null  $backOffMillis
     * @param  array<class-string<Throwable>>|null  $retryableExceptions
     */
    public function __construct(
        string $stepKey,
        public Closure $callback,
        ?string $description = null,
        public int $maxAttempts = 1,
        public bool $retryByDefault = false,
        public ?array $backOffs = null,
        public ?Closure $when = null,
        public ?array $backOffMillis = null,
        public ?array $retryableExceptions = null,
        public ?int $jitterMillis = null,
    ) {
        parent::__construct($stepKey, EntryType::Activity, $description);
    }

    /**
     * @param  array<int>  $backOffs
     * @param  Closure(Throwable): bool  $when
     */
    public function retry(
        int $maxAttempts,
        array $backOffs,
        Closure $when,
    ): static {
        $this->maxAttempts = $maxAttempts;
        $this->backOffs = $backOffs;
        $this->when = $when;

        return $this;
    }

    public function invoke(ProcessHandle $handle): mixed
    {
        $mkException = fn (Throwable $e, bool $retryable) => ActivityException::activityError($handle->id(), $this->stepKey, $e, $retryable);

        try {
            return ($this->callback)();
        } catch (Throwable $e) {
            if ($e instanceof HasRetryStatus) {
                throw $mkException($e, $e->isRetryable());
            } elseif ($this->matchesRetryableExceptions($e)) {
                throw $mkException($e, true);
            } else {
                throw $mkException($e, false);
            }
        }
    }

    private function matchesRetryableExceptions(Throwable $e): bool
    {
        if ($this->retryByDefault) {
            return true;
        }

        if ($this->retryableExceptions) {
            foreach ($this->retryableExceptions as $retryableException) {
                if ($e instanceof $retryableException) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<mixed>|null  $backOffMillis
     * @param  array<class-string<Throwable>>|null  $retryableExceptions
     */
    public function retryPolicy(
        int $maxAttempts = 1,
        bool $retryByDefault = false,
        ?array $backOffMillis = null,
        ?array $retryableExceptions = null,
        ?int $jitterMillis = null,
    ): static {
        $this->maxAttempts = $maxAttempts;
        $this->retryByDefault = $retryByDefault;
        $this->backOffMillis = $backOffMillis;
        $this->retryableExceptions = $retryableExceptions;
        $this->jitterMillis = $jitterMillis;

        return $this;
    }
}
