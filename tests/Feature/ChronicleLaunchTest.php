<?php

declare(strict_types=1);

use Carbon\Carbon;
use Chronicle\Process\Chronicle;
use Chronicle\Process\Contracts\Payload;
use Chronicle\Process\Data\ArrayPayload;
use Chronicle\Process\Data\ProcessHandle;
use Chronicle\Process\Enums\EntryType;
use Chronicle\Process\Models\JournalEntry;
use Chronicle\Process\Models\ProcessInstance;
use Chronicle\Process\Tests\Fixtures\ExecutorProcess;
use Chronicle\Process\Tests\Fixtures\LaunchableProcess;
use Chronicle\Process\Tests\Fixtures\LaunchPayload;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

use function Pest\Laravel\travelTo;

it('dispatches the first execution only after the enclosing transaction commits', function (bool $commit, int $expectedRuns): void {
    config(['queue.default' => 'sync']);

    $chronicle = app(Chronicle::class)
        ->registerProcess(ExecutorProcess::class)
        ->registerPayload(ArrayPayload::class);

    $runs = 0;
    app()->instance(ExecutorProcess::class, new ExecutorProcess(function (Payload $payload) use (&$runs): array {
        $runs++;

        return $payload->jsonSerialize();
    }));

    DB::beginTransaction();

    try {
        $handle = $chronicle->launch(ExecutorProcess::class, ['message' => 'hello']);
        expect($runs)->toBe(0)
            ->and(ProcessInstance::query()->findOrFail($handle->id())->status)->toBe('pending');

        if ($commit) {
            DB::commit();
        }
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
    }

    expect($runs)->toBe($expectedRuns)
        ->and(ProcessInstance::query()->find($handle->id())?->result)->toBe($commit ? ['message' => 'hello'] : null)
        ->and(JournalEntry::query()->count())->toBe($expectedRuns);
})->with([
    'commit' => [true, 1],
    'rollback' => [false, 0],
]);

it('rejects registering a class that does not implement the process contract', function (): void {
    expect(fn () => (new Chronicle)->registerProcess(stdClass::class))
        ->toThrow(InvalidArgumentException::class, 'is not an implementation of Process interface');
});

it('rejects launching an unregistered process', function (): void {
    $chronicle = new Chronicle;

    expect(fn () => $chronicle->launch(LaunchableProcess::class, [], 'shared-key'))
        ->toThrow(InvalidArgumentException::class);

    expect(ProcessInstance::query()->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0);
});

it('launches a registered process and records its launch input', function (Payload|array $payload, string $payloadType, array $expectedPayload): void {
    $chronicle = (new Chronicle)->registerProcess(LaunchableProcess::class);
    $recordedAt = Carbon::parse('2026-11-06 12:00:00');
    travelTo($recordedAt);

    $handle = $chronicle->launch(LaunchableProcess::class, $payload, 'shared-key');

    expect($handle)->toBeInstanceOf(ProcessHandle::class);

    $instance = ProcessInstance::query()->sole();

    expect(Str::isUlid($instance->id))->toBeTrue()
        ->and($instance->process_type)->toBe(LaunchableProcess::getProcessType())
        ->and($instance->key)->toBe('shared-key')
        ->and($instance->active)->toBeTrue()
        ->and($instance->status)->toBe('pending')
        ->and($instance->claim_token)->toBeNull()
        ->and($instance->claim_expires_at)->toBeNull()
        ->and($handle->id())->toBe($instance->id)
        ->and($handle->type())->toBe($instance->process_type)
        ->and($handle->key())->toBe($instance->key)
        ->and($handle->status())->toBe('pending');

    $entry = JournalEntry::query()->sole();

    expect(Str::isUlid($entry->id))->toBeTrue()
        ->and($entry->process_instance_id)->toBe($instance->id)
        ->and($entry->entry_type)->toBe(EntryType::Launch)
        ->and($entry->step_key)->toBe('initial_launch')
        ->and($entry->description)->toBe('Process launched')
        ->and($entry->payload_type)->toBe($payloadType)
        ->and($entry->payload)->toBe($expectedPayload)
        ->and($entry->recorded_at)->toEqual($recordedAt);
})->with([
    'nested array' => [
        ['user_id' => 42, 'options' => ['notify' => true], 'note' => null],
        '__chronicle_array_payload',
        ['user_id' => 42, 'options' => ['notify' => true], 'note' => null],
    ],
    'empty array' => [[], '__chronicle_array_payload', []],
    'custom payload' => [
        new LaunchPayload(['customer_id' => 'cus-123', 'amount' => 1299]),
        'test-launch',
        ['customer_id' => 'cus-123', 'amount' => 1299],
    ],
]);

it('returns the existing active instance without resetting it', function (string $status): void {
    $chronicle = (new Chronicle)->registerProcess(LaunchableProcess::class);
    $instance = ProcessInstance::query()->create([
        'process_type' => LaunchableProcess::getProcessType(),
        'key' => 'shared-key',
        'active' => true,
        'status' => $status,
        'claim_token' => (string) Str::uuid(),
        'claim_expires_at' => now()->addMinute(),
        'document' => ['existing' => true],
    ]);
    $original = $instance->refresh()->getRawOriginal();

    $handle = $chronicle->launch(LaunchableProcess::class, [], 'shared-key');

    expect($handle)->toBeInstanceOf(ProcessHandle::class);

    expect($handle->id())->toBe($instance->id)
        ->and($handle->type())->toBe($instance->process_type)
        ->and($handle->key())->toBe($instance->key)
        ->and($handle->status())->toBe($status)
        ->and(ProcessInstance::query()->count())->toBe(1)
        ->and($instance->fresh()->getRawOriginal())->toBe($original)
        ->and(JournalEntry::query()->count())->toBe(0);
})->with(['pending', 'running', 'suspended']);

it('preserves the original launch entry when an instance is launched again', function (): void {
    $chronicle = (new Chronicle)->registerProcess(LaunchableProcess::class);
    $recordedAt = Carbon::parse('2026-11-06 12:00:00');
    travelTo($recordedAt);

    $first = $chronicle->launch(LaunchableProcess::class, ['message' => 'original'], 'shared-key');
    $entry = JournalEntry::query()->sole();
    $original = $entry->getRawOriginal();

    travelTo($recordedAt->copy()->addHour());
    $second = $chronicle->launch(LaunchableProcess::class, ['message' => 'replacement'], 'shared-key');
    $entry->refresh();

    expect($second->id())->toBe($first->id())
        ->and(ProcessInstance::query()->count())->toBe(1)
        ->and(JournalEntry::query()->count())->toBe(1)
        ->and($entry->getRawOriginal())->toBe($original)
        ->and($entry->payload)->toBe(['message' => 'original'])
        ->and($entry->recorded_at)->toEqual($recordedAt);
});

it('creates a new instance when the same key only has an inactive instance', function (string $status): void {
    $chronicle = (new Chronicle)->registerProcess(LaunchableProcess::class);
    $previous = ProcessInstance::query()->create([
        'process_type' => LaunchableProcess::getProcessType(),
        'key' => 'shared-key',
        'active' => false,
        'status' => $status,
        'document' => ['previous' => true],
    ])->refresh();
    $original = $previous->getRawOriginal();

    $handle = $chronicle->launch(LaunchableProcess::class, [], 'shared-key');

    expect($handle)->toBeInstanceOf(ProcessHandle::class);
    expect($handle->id())->not()->toEqual($previous->id);

    $instance = ProcessInstance::query()->where('active', true)->sole();

    expect($instance->id)->not->toBe($previous->id)
        ->and($instance->status)->toBe('pending')
        ->and($instance->key)->toBe('shared-key')
        ->and($handle->id())->toBe($instance->id)
        ->and(ProcessInstance::query()->count())->toBe(2)
        ->and($previous->fresh()->getRawOriginal())->toBe($original);

    $entry = JournalEntry::query()->sole();

    expect($entry->process_instance_id)->toBe($instance->id)
        ->and($entry->entry_type)->toBe(EntryType::Launch)
        ->and($entry->payload)->toBe([]);
})->with(['completed', 'failed']);

it('creates separate active instances for different keys', function (): void {
    $chronicle = (new Chronicle)->registerProcess(LaunchableProcess::class);

    $first = $chronicle->launch(LaunchableProcess::class, ['message' => 'first'], 'first-key');
    $second = $chronicle->launch(LaunchableProcess::class, ['message' => 'second'], 'second-key');

    expect($first)->toBeInstanceOf(ProcessHandle::class)
        ->and($second)->toBeInstanceOf(ProcessHandle::class);

    expect($first->id())->not->toBe($second->id())
        ->and($first->key())->toBe('first-key')
        ->and($second->key())->toBe('second-key')
        ->and(ProcessInstance::query()->where('active', true)->count())->toBe(2);

    expect(JournalEntry::query()->where('entry_type', 'launch')->pluck('process_instance_id')->all())
        ->toEqualCanonicalizing([$first->id(), $second->id()]);

    expect(JournalEntry::query()->where('process_instance_id', $first->id())->sole()->payload)
        ->toBe(['message' => 'first'])
        ->and(JournalEntry::query()->where('process_instance_id', $second->id())->sole()->payload)
        ->toBe(['message' => 'second']);
});

it('creates a new instance for each launch without a key', function (): void {
    $chronicle = (new Chronicle)->registerProcess(LaunchableProcess::class);

    $first = $chronicle->launch(LaunchableProcess::class, ['message' => 'first']);
    $second = $chronicle->launch(LaunchableProcess::class, ['message' => 'second']);

    expect($first)->toBeInstanceOf(ProcessHandle::class)
        ->and($second)->toBeInstanceOf(ProcessHandle::class);

    expect($first->id())->not->toBe($second->id())
        ->and($first->key())->toBeNull()
        ->and($second->key())->toBeNull()
        ->and(ProcessInstance::query()->whereNull('key')->count())->toBe(2);

    expect(JournalEntry::query()->where('entry_type', 'launch')->pluck('process_instance_id')->all())
        ->toEqualCanonicalizing([$first->id(), $second->id()]);

    expect(JournalEntry::query()->where('process_instance_id', $first->id())->sole()->payload)
        ->toBe(['message' => 'first'])
        ->and(JournalEntry::query()->where('process_instance_id', $second->id())->sole()->payload)
        ->toBe(['message' => 'second']);
});
