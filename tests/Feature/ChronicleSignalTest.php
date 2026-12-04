<?php

declare(strict_types=1);

use Faest\Chronicle\Data\ArrayPayload;
use Faest\Chronicle\Data\CommonScalarPayload;
use Faest\Chronicle\Data\ProcessHandle;
use Faest\Chronicle\Enums\EntryType;
use Faest\Chronicle\Enums\ExecutionOutcome;
use Faest\Chronicle\Executor;
use Faest\Chronicle\Facades\Chronicle;
use Faest\Chronicle\Jobs\ExecuteProcess;
use Faest\Chronicle\Models\JournalEntry;
use Faest\Chronicle\Models\ProcessInstance;
use Faest\Chronicle\Scheduler;
use Faest\Chronicle\Steps;
use Faest\Chronicle\Tests\Fixtures\ExecutorProcess;
use Faest\Chronicle\Tests\Fixtures\LaunchPayload;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/../Support/ExecutorFixtures.php';

it('records a signal from Artisan for the addressed instance', function (bool $byId): void {
    $handle = launchExecutorProcess(fn (): array => []);
    $address = $byId
        ? ['--id' => $handle->id()]
        : ['--process' => $handle->type(), '--key' => $handle->key()];

    $this->artisan('chronicle:signal', $address + [
        'name' => 'approved',
        '--payload' => '{"decision":"approve"}',
    ])->expectsOutputToContain($handle->id())->assertSuccessful();

    $signal = JournalEntry::query()->where('entry_type', EntryType::Signal)->sole();

    expect($signal->process_instance_id)->toBe($handle->id())
        ->and($signal->step_key)->toBe('approved')
        ->and($signal->payload)->toBe(['decision' => 'approve']);
})->with(['instance ID' => [true], 'type and key' => [false]]);

it('reports when an Artisan signal targets a missing instance', function (): void {
    $this->artisan('chronicle:signal', ['name' => 'approved', '--id' => 'missing'])
        ->expectsOutputToContain('No active process instance matches that address.')
        ->assertFailed();

    expect(JournalEntry::query()->count())->toBe(0);
});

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
