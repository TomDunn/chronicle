<?php

declare(strict_types=1);

use Faest\Chronicle\Data\ArrayPayload;
use Faest\Chronicle\Data\CommonScalarPayload;
use Faest\Chronicle\Data\ProcessHandle;
use Faest\Chronicle\Data\SignalDelivered;
use Faest\Chronicle\Data\SignalReceived;
use Faest\Chronicle\Enums\EntryType;
use Faest\Chronicle\Enums\ExecutionOutcome;
use Faest\Chronicle\Enums\SignalDeliveryOutcome;
use Faest\Chronicle\Exceptions\SignalTimeoutException;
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

use function Pest\Laravel\travelTo;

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

it('records a signal only once per instance and name even after consumption', function (): void {
    travelTo(new DateTimeImmutable('2026-12-07 12:00:00.100000'));
    $handle = launchExecutorProcess(fn (): array => []);
    $other = Chronicle::launch(ExecutorProcess::class, [], key: 'another-instance');
    $signals = JournalEntry::query()->where('entry_type', EntryType::Signal);

    $delivery = Chronicle::signalOnce('approved', instanceId: $handle->id(), payload: ['decision' => 'first']);
    expect($delivery)->toBeInstanceOf(SignalDelivered::class)
        ->and($delivery->processHandle->id())->toBe($handle->id())
        ->and($delivery->signalDeliveryOutcome)->toBe(SignalDeliveryOutcome::Delivered);

    $signal = $signals->sole();
    $original = $signal->getRawOriginal();

    travelTo(now()->addSecond());
    $duplicate = Chronicle::signalOnce('approved', process: $handle->type(), key: $handle->key(), payload: ['decision' => 'second']);
    expect($duplicate->processHandle->id())->toBe($handle->id())
        ->and($duplicate->signalDeliveryOutcome)->toBe(SignalDeliveryOutcome::PreviouslyDelivered)
        ->and($signals->sole()->getRawOriginal())->toBe($original);

    $wait = JournalEntry::query()->create([
        'process_instance_id' => $handle->id(),
        'entry_type' => EntryType::SignalWait,
        'step_key' => 'approval',
        'sequence' => 1,
    ]);
    $signal->update(['consumed_by' => $wait->id]);
    $duplicate = Chronicle::signalOnce('approved', instanceId: $handle->id(), payload: ['decision' => 'third']);

    expect($duplicate->signalDeliveryOutcome)->toBe(SignalDeliveryOutcome::PreviouslyDelivered)
        ->and($signals->sole()->getRawOriginal())->toBe(array_replace($original, ['consumed_by' => $wait->id]))
        ->and($signal->payload)->toBe(['decision' => 'first']);

    Chronicle::signalOnce('rejected', instanceId: $handle->id());
    Chronicle::signalOnce('approved', instanceId: $other->id());

    expect($signals->count())->toBe(3);
});

it('delivers the typed signal in an envelope with its recorded timestamp through the scheduler', function (): void {
    Queue::fake();
    travelTo(new DateTimeImmutable('2026-12-07 12:00:00.100000'));
    $deadline = now()->addMilliseconds(400)->toImmutable();
    $received = null;
    $handle = launchExecutorProcess(function () use ($deadline, &$received): Generator {
        $received = yield Steps::awaitSignal('approval', 'approved', deadline: $deadline);

        return $received->payload->jsonSerialize();
    });
    $executor = app(Executor::class);
    $scheduler = app(Scheduler::class);

    expect($executor->execute($handle)->outcome)->toBe(ExecutionOutcome::Suspended);
    $wait = JournalEntry::query()->where('entry_type', EntryType::SignalWait)->sole();
    expect($wait->payload['deadline'])->toBe($deadline->format('Y-m-d\TH:i:s.uP'));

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

    travelTo($deadline->modify('+1 second'));
    expect($scheduler->dispatchEligibleProcesses())->toBe(1);
    Queue::assertPushed(ExecuteProcess::class, 2);
    expect($executor->execute($target)->result)->toBe(['decision' => 'approve'])
        ->and($received)->toBeInstanceOf(SignalReceived::class)
        ->and($received->payload)->toBeInstanceOf(LaunchPayload::class)
        ->and($received->receivedAt)->toEqual($record->recorded_at)
        ->and($record->fresh()->consumed_by)->toBe(JournalEntry::query()->where('entry_type', EntryType::SignalWait)->sole()->id);
});

it('throws a signal timeout for a signal at or after the deadline without consuming it', function (bool $replaying, int $delayMicros): void {
    travelTo(new DateTimeImmutable('2026-12-07 12:00:00.100000'));
    $deadline = now()->addMilliseconds(400)->toImmutable();
    $handle = launchExecutorProcess(function () use ($deadline): Generator {
        try {
            yield Steps::awaitSignal('approval', 'approved', deadline: $deadline);
        } catch (SignalTimeoutException) {
            return ['timed_out' => true];
        }

        return ['timed_out' => false];
    });
    $executor = app(Executor::class);

    if ($replaying) {
        expect($executor->execute($handle)->outcome)->toBe(ExecutionOutcome::Suspended);
    }

    travelTo($deadline->modify("+{$delayMicros} microseconds"));
    Chronicle::signal('approved', instanceId: $handle->id(), payload: ['decision' => 'approve']);

    if ($replaying) {
        expect(app(Scheduler::class)->dispatchEligibleProcesses())->toBe(1);
    }

    expect($executor->execute($handle)->result)->toBe(['timed_out' => true])
        ->and(JournalEntry::query()->where('entry_type', EntryType::Signal)->sole()->consumed_by)->toBeNull();
})->with(['on first execution' => [false], 'on replay' => [true]])
    ->with(['at the deadline' => [0], 'after the deadline' => [100000]]);

it('keeps the recorded deadline on an early replay and fails at the deadline if the timeout escapes', function (): void {
    travelTo(new DateTimeImmutable('2026-12-07 12:00:00'));
    $deadline = now()->addSecond()->toImmutable();
    $declaredDeadline = $deadline;
    $handle = launchExecutorProcess(function () use (&$declaredDeadline): Generator {
        yield Steps::awaitSignal('approval', 'approved', deadline: $declaredDeadline);
    });
    $executor = app(Executor::class);
    $instance = ProcessInstance::query()->sole();

    expect($executor->execute($handle)->outcome)->toBe(ExecutionOutcome::Suspended);
    $declaredDeadline = $deadline->modify('+1 day');
    $instance->refresh()->update(['status' => 'pending']);
    expect($executor->execute($handle)->outcome)->toBe(ExecutionOutcome::Suspended)
        ->and($instance->refresh()->suspended_until)->toEqual($deadline);

    travelTo($deadline);
    expect(app(Scheduler::class)->dispatchEligibleProcesses())->toBe(1);
    $summary = $executor->execute($handle);
    $failure = JournalEntry::query()->where('entry_type', EntryType::ProcessFailure)->sole();

    expect($summary->outcome)->toBe(ExecutionOutcome::Failed)
        ->and($summary->error)->toBeInstanceOf(SignalTimeoutException::class)
        ->and($failure->step_key)->toBe('approval')
        ->and($failure->sequence)->toBe(1);
});

it('buffers a signal without a payload for the active instance with a given process and key', function (string $process): void {
    $handler = function (): Generator {
        $signal = yield Steps::awaitSignal('approval', 'approved');

        return ['received' => $signal instanceof SignalReceived && $signal->payload === null];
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

        return $signal->payload->value();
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
