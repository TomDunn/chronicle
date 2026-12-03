<?php

declare(strict_types=1);

use Chronicle\Process\Data\ArrayPayload;
use Chronicle\Process\Data\CommonScalarPayload;
use Chronicle\Process\Data\ProcessHandle;
use Chronicle\Process\Enums\EntryType;
use Chronicle\Process\Enums\ExecutionOutcome;
use Chronicle\Process\Executor;
use Chronicle\Process\Facades\Chronicle;
use Chronicle\Process\Jobs\ExecuteProcess;
use Chronicle\Process\Models\JournalEntry;
use Chronicle\Process\Models\ProcessInstance;
use Chronicle\Process\Scheduler;
use Chronicle\Process\Steps;
use Chronicle\Process\Tests\Fixtures\ExecutorProcess;
use Chronicle\Process\Tests\Fixtures\LaunchPayload;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/../Support/ExecutorFixtures.php';

it('delivers a typed signal to the matching wait through the scheduler', function (): void {
    Queue::fake();
    $handle = launchExecutorProcess(function (): Generator {
        $signal = yield Steps::awaitSignal('approval', 'approved');

        return $signal->payload;
    });
    $executor = app(Executor::class);
    $scheduler = app(Scheduler::class);

    expect($executor->execute($handle)->outcome)->toBe(ExecutionOutcome::Suspended);

    Chronicle::signal('unrelated', instanceId: $handle->id(), payload: ['ignored' => true]);
    $unrelated = JournalEntry::query()->where('entry_type', EntryType::Signal)->sole();

    expect($unrelated->payload_type)->toBe(ArrayPayload::type())
        ->and($unrelated->payload)->toBe(['ignored' => true])
        ->and($scheduler->dispatchEligibleProcesses())->toBe(0);

    $payload = new LaunchPayload(['decision' => 'approve']);
    $target = Chronicle::signal('approved', instanceId: $handle->id(), payload: $payload);
    $record = JournalEntry::query()->where('entry_type', EntryType::Signal)->where('step_key', 'approved')->sole();

    expect($target)->toBeInstanceOf(ProcessHandle::class)
        ->and($target->id())->toBe($handle->id())
        ->and($target->key())->toBe($handle->key())
        ->and($target->isSuspended())->toBeTrue()
        ->and($record->process_instance_id)->toBe($handle->id())
        ->and($record->payload_type)->toBe(LaunchPayload::type())
        ->and($record->payload)->toBe($payload->jsonSerialize())
        ->and($record->sequence)->toBeNull()
        ->and($record->consumed_by)->toBeNull();
    Queue::assertPushed(ExecuteProcess::class, 1);

    expect($scheduler->dispatchEligibleProcesses())->toBe(1);
    Queue::assertPushed(ExecuteProcess::class, 2);
    expect($executor->execute($target)->result)->toBe(['decision' => 'approve'])
        ->and($record->fresh()->consumed_by)->toBe(JournalEntry::query()->where('entry_type', EntryType::SignalWait)->sole()->id);
});

it('buffers a signal without a payload for the active instance with a given process and key', function (string $process): void {
    $handler = function (): Generator {
        $signal = yield Steps::awaitSignal('approval', 'approved');

        return ['received' => $signal->payload === null];
    };
    $old = launchExecutorProcess($handler);
    ProcessInstance::query()->whereKey($old->id())->update(['active' => false, 'status' => 'completed']);
    $current = launchExecutorProcess($handler);

    $target = Chronicle::signal('approved', process: $process, key: $current->key());
    $record = JournalEntry::query()->where('entry_type', EntryType::Signal)->sole();

    expect($target->id())->toBe($current->id())
        ->and($target->status())->toBe('pending')
        ->and($record->process_instance_id)->toBe($current->id())
        ->and($record->payload)->toBeNull()
        ->and($record->payload_type)->toBeNull()
        ->and(app(Executor::class)->execute($target)->result)->toBe(['received' => true]);
})->with([
    'registered class' => [ExecutorProcess::class],
    'process type' => [ExecutorProcess::getProcessType()],
]);

it('delivers common scalar signal payloads without dropping falsy values', function (bool|int|string $value): void {
    $handle = launchExecutorProcess(function (): Generator {
        $signal = yield Steps::awaitSignal('approval', 'approved');

        return CommonScalarPayload::fromPayload($signal->payload)->value();
    });

    Chronicle::signal('approved', instanceId: $handle->id(), payload: $value);

    $record = JournalEntry::query()->where('entry_type', EntryType::Signal)->sole();
    $summary = app(Executor::class)->execute($handle);

    expect($record->payload_type)->toBe(CommonScalarPayload::type())
        ->and($summary->outcome)->toBe(ExecutionOutcome::Completed)
        ->and($summary->result)->toBe($value);
})->with([
    'false' => [false],
    'zero' => [0],
    'empty string' => [''],
]);

it('returns null for signals addressed to a missing or inactive instance', function (): void {
    $handle = launchExecutorProcess(fn (): array => []);

    expect(Chronicle::signal('approved', process: 'different-type', key: $handle->key()))->toBeNull();

    ProcessInstance::query()->whereKey($handle->id())->update(['active' => false, 'status' => 'completed']);

    expect(Chronicle::signal('approved', instanceId: $handle->id()))->toBeNull()
        ->and(Chronicle::signal('approved', process: ExecutorProcess::class, key: $handle->key()))->toBeNull()
        ->and(JournalEntry::query()->where('entry_type', EntryType::Signal)->exists())->toBeFalse();
});

it('rejects incomplete or ambiguous signal arguments', function (string $name, array $target): void {
    expect(fn () => Chronicle::signal($name, ...$target))->toThrow(InvalidArgumentException::class);
})->with([
    'blank name' => [' ', ['instanceId' => 'instance']],
    'no target' => ['approved', []],
    'process without key' => ['approved', ['process' => 'executor-test']],
    'key without process' => ['approved', ['key' => 'executor-key']],
    'both target modes' => ['approved', ['instanceId' => 'instance', 'process' => 'executor-test', 'key' => 'executor-key']],
]);
