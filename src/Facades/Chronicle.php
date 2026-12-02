<?php

declare(strict_types=1);

namespace Chronicle\Process\Facades;

use Chronicle\Process\Chronicle as ChronicleService;
use Chronicle\Process\Contracts\Payload;
use Chronicle\Process\Contracts\Process;
use Chronicle\Process\Data\ProcessHandle;
use Illuminate\Support\Facades\Facade;

/**
 * @method static ChronicleService registerProcess(string $process)
 * @method static ChronicleService registerPayload(class-string<Payload> $payload)
 * @method static Payload deserializePayload(string $type, array<string, mixed> $data)
 * @method static ProcessHandle launch(class-string<Process<*>> $process, Payload|array<string, mixed> $payload, string|null $key = null)
 * @method static null launchAndProcess(string $process, list<mixed> $params, string|null $key = null)
 * @method static null run(string $process, list<mixed> $params, string|null $key = null)
 * @method static null signal(string $signalName, string|null $instanceId = null, string|null $process = null, string|null $key = null, Payload|null $payload = null)
 * @method static null signalAndProcess(string $signalName, string|null $instanceId = null, string|null $process = null, string|null $key = null, Payload|null $payload = null)
 *
 * @see ChronicleService
 */
class Chronicle extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return ChronicleService::class;
    }
}
