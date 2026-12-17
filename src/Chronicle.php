<?php

declare(strict_types=1);

namespace Faest\Chronicle;

use Faest\Chronicle\Contracts\Payload;
use Faest\Chronicle\Contracts\Process;
use Faest\Chronicle\Data\ArrayPayload;
use Faest\Chronicle\Data\CommonScalarPayload;
use Faest\Chronicle\Data\ProcessHandle;
use Faest\Chronicle\Data\SignalDelivered;
use Faest\Chronicle\Enums\EntryType;
use Faest\Chronicle\Enums\SignalDeliveryOutcome;
use Faest\Chronicle\Exceptions\InvalidPayloadException;
use Faest\Chronicle\Exceptions\SignalConflictException;
use Faest\Chronicle\Jobs\ExecuteProcess;
use Faest\Chronicle\Models\JournalEntry;
use Faest\Chronicle\Models\ProcessInstance;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Json;
use Illuminate\Database\Eloquent\JsonEncodingException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;

final class Chronicle
{
    /** @var array<string, class-string<Process<Payload>>> */
    private array $processRegistry = [];

    /** @var array<string, class-string<Payload>> */
    private array $payloadRegistry = [];

    public function registerProcess(string $process): self
    {
        if (! is_a($process, Process::class, true)) {
            throw new InvalidArgumentException("$process is not an implementation of Process interface");
        }

        $this->processRegistry[$process::getProcessType()] = $process;

        return $this;
    }

    /**
     * @return Process<Payload>
     */
    public function resolveProcess(string $processType): Process
    {
        if (! array_key_exists($processType, $this->processRegistry)) {
            throw new InvalidArgumentException("$processType is not registered");
        }

        return app($this->processRegistry[$processType]);
    }

    /**
     * @param  class-string<Payload>  $payload
     */
    public function registerPayload(string $payload): self
    {
        $this->payloadRegistry[$payload::type()] = $payload;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function deserializePayload(string $type, array $data): Payload
    {
        if (! array_key_exists($type, $this->payloadRegistry)) {
            throw InvalidPayloadException::unregisteredType($type);
        }

        return $this->payloadRegistry[$type]::fromPayload($data);
    }

    public function toPayload(mixed $payload): Payload
    {
        if ($payload instanceof Payload) {
            return $payload;
        }

        if (is_array($payload)) {
            return ArrayPayload::make($payload);
        }

        return CommonScalarPayload::make($payload);
    }

    /**
     * @return array<string, mixed>
     */
    public function serializePayload(mixed $payload): array
    {
        return $this->toPayload($payload)->jsonSerialize();
    }

    /**
     * Record a launch for a registered process type or class and dispatch its first execution after commit.
     *
     * @param  array<string, mixed>|Payload  $payload
     */
    public function launch(
        string $process,
        Payload|array $payload,
        ?string $key = null,
    ): ProcessHandle {
        if (! in_array($process, $this->processRegistry, true)) {
            $process = $this->processRegistry[$process] ?? throw new InvalidArgumentException("$process is not registered");
        }

        return DB::connection()->transaction(function () use ($key, $process, $payload) {
            $instance = null;

            if ($key === null) {
                $instance = ProcessInstance::query()->create([
                    'process_type' => $process::getProcessType(),
                    'active' => true,
                    'key' => $key,
                    'status' => 'pending',
                    'document' => [],
                ]);
            } else {
                $instance = ProcessInstance::query()->createOrFirst(
                    ['key' => $key, 'process_type' => $process::getProcessType(), 'active' => true],
                    [
                        'status' => 'pending',
                        'document' => [],
                    ],
                );
            }

            if ($instance->wasRecentlyCreated) {
                if (! $payload instanceof Payload) {
                    $payload = ArrayPayload::make($payload);
                }

                JournalEntry::query()->createOrFirst([
                    'process_instance_id' => $instance->id,
                    'entry_type' => 'launch',
                ], [
                    'description' => 'Process launched',
                    'payload_type' => $payload->type(),
                    'payload' => $payload->jsonSerialize(),
                    'step_key' => 'initial_launch',
                    'sequence' => 0,
                ]);

                ExecuteProcess::dispatch($instance)->afterCommit();
            }

            return $instance->toHandle();
        });
    }

    /**
     * Placeholder for launching a new process and executing synchronously until blocked.
     *
     * @param  list<mixed>  $params
     */
    public function launchAndProcess(
        string $process,
        array $params,
        ?string $key = null,
    ): null {
        return null;
    }

    /**
     * Alias for launchAndProcess
     *
     * @param  list<mixed>  $params
     */
    public function run(
        string $process,
        array $params,
        ?string $key = null,
    ): null {
        return null;
    }

    /**
     * Record a signal for an active instance by ID or by process type and key.
     * The process argument also accepts a registered process class name.
     * A non-null payload is normalized by toPayload().
     */
    public function signal(
        string $signalName,
        ?string $instanceId = null,
        ?string $process = null,
        ?string $key = null,
        mixed $payload = null,
    ): ?ProcessHandle {
        if (trim($signalName) === '') {
            throw new InvalidArgumentException('The signal name cannot be blank.');
        }

        $this->validateProcessLocator($instanceId, $process, $key);

        return DB::connection()->transaction(function () use ($signalName, $instanceId, $process, $key, $payload): ?ProcessHandle {
            $instance = $this->locateInstance($instanceId, $process, $key)->lockForUpdate()->first();

            if ($instance === null) {
                return null;
            }

            $payload = $payload === null ? null : $this->toPayload($payload);

            JournalEntry::query()->create([
                'process_instance_id' => $instance->id,
                'entry_type' => EntryType::Signal,
                'step_key' => $signalName,
                'payload_type' => $payload?->type(),
                'payload' => $payload?->jsonSerialize(),
            ]);

            return $instance->toHandle();
        });
    }

    public function signalOnce(
        string $signalName,
        ?string $instanceId = null,
        ?string $process = null,
        ?string $key = null,
        mixed $payload = null,
    ): SignalDelivered {
        return $this->recordSignalOnce($signalName, $instanceId, $process, $key, $payload);
    }

    /** @throws SignalConflictException */
    public function signalOnceAndProcess(
        string $signalName,
        ?string $instanceId = null,
        ?string $process = null,
        ?string $key = null,
        mixed $payload = null,
    ): SignalDelivered {
        $connection = DB::connection();
        $delivery = $this->recordSignalOnce($signalName, $instanceId, $process, $key, $payload, forProcessing: true);
        $handle = $delivery->processHandle;

        if ($connection->transactionLevel() > 0) {
            $connection->afterCommit(fn () => app(Executor::class)->execute($handle, includeSuspended: true));

            return $delivery;
        }

        $summary = app(Executor::class)->execute($handle, includeSuspended: true);
        $instance = ProcessInstance::query()->useWritePdo()->findOrFail($handle->id());

        return new SignalDelivered($instance->toHandle(), $delivery->signalDeliveryOutcome, $summary);
    }

    private function recordSignalOnce(
        string $signalName,
        ?string $instanceId,
        ?string $process,
        ?string $key,
        mixed $payload,
        bool $forProcessing = false,
    ): SignalDelivered {
        if (trim($signalName) === '') {
            throw new InvalidArgumentException('The signal name cannot be blank.');
        }

        $this->validateProcessLocator($instanceId, $process, $key);

        return DB::connection()->transaction(function () use ($signalName, $instanceId, $process, $key, $payload, $forProcessing): SignalDelivered {
            $instance = $this->locateInstance($instanceId, $process, $key, includeInactiveById: $forProcessing)
                ->lockForUpdate()
                ->firstOrFail();

            $existing = JournalEntry::query()
                ->where('process_instance_id', $instance->id)
                ->where('entry_type', EntryType::Signal)
                ->where('step_key', $signalName)
                ->orderBy('recorded_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if ($existing === null && ! $instance->active) {
                throw (new ModelNotFoundException)->setModel(ProcessInstance::class, [$instance->id]);
            }

            $payload = $payload === null ? null : $this->toPayload($payload);

            if ($existing !== null) {
                if ($forProcessing && ! $this->matchesSignalPayload($existing, $payload)) {
                    throw new SignalConflictException("Signal [$signalName] was already recorded with a different payload.");
                }

                return new SignalDelivered($instance->toHandle(), SignalDeliveryOutcome::PreviouslyDelivered);
            }

            JournalEntry::query()->create([
                'process_instance_id' => $instance->id,
                'entry_type' => EntryType::Signal,
                'step_key' => $signalName,
                'payload_type' => $payload?->type(),
                'payload' => $payload?->jsonSerialize(),
            ]);

            return new SignalDelivered($instance->toHandle(), SignalDeliveryOutcome::Delivered);
        }, attempts: 3);
    }

    private function matchesSignalPayload(JournalEntry $entry, ?Payload $payload): bool
    {
        if ($entry->payload_type !== $payload?->type()) {
            return false;
        }

        if ($payload === null) {
            return $entry->payload === null;
        }

        $encoded = Json::encode($payload->jsonSerialize());

        if (! is_string($encoded)) {
            throw JsonEncodingException::forAttribute($entry, 'payload', json_last_error_msg());
        }

        // Preserve JSON objects, including empty objects and objects with numeric keys.
        $stored = Json::decode($entry->getRawOriginal('payload'), false);
        $submitted = Json::decode($encoded, false);

        return json_encode($this->sortJsonObjectKeys($stored), JSON_THROW_ON_ERROR)
            === json_encode($this->sortJsonObjectKeys($submitted), JSON_THROW_ON_ERROR);
    }

    private function sortJsonObjectKeys(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $properties = get_object_vars($value);
            ksort($properties, SORT_STRING);

            return (object) array_map($this->sortJsonObjectKeys(...), $properties);
        }

        return is_array($value) ? array_map($this->sortJsonObjectKeys(...), $value) : $value;
    }

    /**
     * Placeholder for sending a signal and executing synchronously until blocked.
     */
    public function signalAndProcess(
        string $signalName,
        ?string $instanceId = null,
        ?string $process = null,
        ?string $key = null,
        ?Payload $payload = null,
    ): null {
        return null;
    }

    public function resume(string $instanceId): void
    {
        DB::connection()->transaction(function () use ($instanceId) {
            /** @var ProcessInstance $instance */
            $instance = ProcessInstance::query()
                ->whereKey($instanceId)
                ->lockForUpdate()
                ->firstOrFail();

            $failure = JournalEntry::query()
                ->where('process_instance_id', $instance->id)
                ->whereIn('entry_type', [EntryType::ProcessFailure, EntryType::ActivityFailed])
                ->whereNotIn('id', JournalEntry::query()
                    ->where('process_instance_id', $instance->id)
                    ->where('entry_type', EntryType::Resume)
                    ->whereNotNull('consumed_by')
                    ->select('consumed_by'))
                ->first();

            if ($failure) {
                JournalEntry::query()->create([
                    'process_instance_id' => $instance->id,
                    'consumed_by' => $failure->id,
                    'step_key' => $failure->step_key,
                    'entry_type' => EntryType::Resume,
                ]);

                $instance->clearSuspensionConditions()->suspended()->save();
            }
        });
    }

    private function validateProcessLocator(
        ?string $instanceId = null,
        ?string $process = null,
        ?string $key = null,
    ): void {
        $byId = $instanceId !== null && $instanceId !== '' && $process === null && $key === null;
        $byKey = $instanceId === null && $process !== null && $process !== '' && $key !== null && $key !== '';

        if (! $byId && ! $byKey) {
            throw new InvalidArgumentException('Address the signal by instance ID or by process and key.');
        }
    }

    /**
     * @return Builder<ProcessInstance>
     */
    private function locateInstance(
        ?string $instanceId = null,
        ?string $process = null,
        ?string $key = null,
        bool $includeInactiveById = false,
    ): Builder {
        $instances = ProcessInstance::query();

        if ($instanceId === null || ! $includeInactiveById) {
            $instances->where('active', true);
        }

        if ($instanceId !== null) {
            $instances->whereKey($instanceId);
        } else {
            $registeredType = array_search($process, $this->processRegistry, true);
            $instances->where('process_type', $registeredType === false ? $process : $registeredType)
                ->where('key', $key);
        }

        return $instances;
    }

    // findInstanceById - returns a process instance if it exists, does not acquire locks
    // accepts an optional process type string to narrow results to the specificied type

    // findInstanceByKey - returns an active process instance if it exists with the
    // matching key. Null otherwise. An optional process type string is accepted.

    // queryProcessInstancesByKey - returns all process instances with the key, active or not.

    // message (?string $processInstanceId = null, ?string $key = null, ?string $processType = null, MessagePayload $payload)
    // send a message to a process
}
