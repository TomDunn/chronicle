<?php

declare(strict_types=1);

namespace Faest\Chronicle\Facades;

use Faest\Chronicle\Chronicle as ChronicleService;
use Faest\Chronicle\Contracts\Payload;
use Faest\Chronicle\Data\ProcessHandle;
use Faest\Chronicle\Data\SignalDelivered;
use Illuminate\Support\Facades\Facade;

/**
 * @method static ChronicleService registerProcess(string $process)
 * @method static ChronicleService registerPayload(class-string<Payload> $payload)
 * @method static Payload deserializePayload(string $type, array<string, mixed> $data)
 * @method static ProcessHandle launch(string $process, Payload|array<string, mixed> $payload, string|null $key = null)
 * @method static null launchAndProcess(string $process, list<mixed> $params, string|null $key = null)
 * @method static null run(string $process, list<mixed> $params, string|null $key = null)
 * @method static ProcessHandle|null signal(string $signalName, string|null $instanceId = null, string|null $process = null, string|null $key = null, mixed $payload = null)
 * @method static SignalDelivered signalOnce(string $signalName, string|null $instanceId = null, string|null $process = null, string|null $key = null, mixed $payload = null)
 * @method static SignalDelivered signalOnceAndProcess(string $signalName, string|null $instanceId = null, string|null $process = null, string|null $key = null, mixed $payload = null)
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
