<?php

declare(strict_types=1);

namespace Chronicle\Process\Steps;

use Chronicle\Process\Enums\EntryType;
use Closure;

final class ActivityStep extends Step
{
    /**
     * @param  Closure(): mixed  $callback
     * @param  array<int>  $backOffs
     * @param  Closure(Throwable): bool  $when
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
