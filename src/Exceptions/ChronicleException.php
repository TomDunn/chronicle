<?php

declare(strict_types=1);

namespace Faest\Chronicle\Exceptions;

use Faest\Chronicle\Contracts\HasRetryStatus;
use Throwable;

/**
 * Marker interface for all exceptions thrown by Chronicle.
 */
interface ChronicleException extends HasRetryStatus, Throwable
{
    //
}
