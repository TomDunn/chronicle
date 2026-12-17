<?php

declare(strict_types=1);

namespace Faest\Chronicle\Exceptions;

use RuntimeException;

final class SignalConflictException extends RuntimeException implements ChronicleException
{
    use NonRetryable;
}
