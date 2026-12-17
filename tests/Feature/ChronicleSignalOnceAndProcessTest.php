<?php

declare(strict_types=1);

use Faest\Chronicle\Data\SignalReceived;
use Faest\Chronicle\Enums\EntryType;
use Faest\Chronicle\Enums\ExecutionOutcome;
use Faest\Chronicle\Enums\SignalDeliveryOutcome;
use Faest\Chronicle\Exceptions\SignalConflictException;
use Faest\Chronicle\Executor;
use Faest\Chronicle\Facades\Chronicle;
use Faest\Chronicle\Models\JournalEntry;
use Faest\Chronicle\Models\ProcessInstance;
use Faest\Chronicle\Scheduler;
use Faest\Chronicle\Steps;
use Faest\Chronicle\Tests\Fixtures\ExecutorProcess;
use Faest\Chronicle\Tests\Fixtures\LaunchPayload;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

require_once __DIR__.'/../Support/ExecutorFixtures.php';

it('wakes a suspended process and returns the original delivery on a retry after completion', function (): void {
    $handle = launchExecutorProcess(function (): Generator {
        /** @var SignalReceived $signal */
        $signal = yield Steps::awaitSignal('review', 'reviewed');

        return $signal->payload?->jsonSerialize();
    });
    $executor = app(Executor::class);
    expect($executor->execute($handle)->outcome)->toBe(ExecutionOutcome::Suspended);

    $payload = ['review' => ['approved' => true, 'reviewer' => 7], 'items' => [1, 2]];
    $delivery = Chronicle::signalOnceAndProcess('reviewed', process: ExecutorProcess::class, key: $handle->key(), payload: $payload);
    $signals = JournalEntry::query()->where('entry_type', EntryType::Signal);
    $original = $signals->sole();
    $wait = JournalEntry::query()->where('entry_type', EntryType::SignalWait)->sole();

    expect($delivery->signalDeliveryOutcome)->toBe(SignalDeliveryOutcome::Delivered)
        ->and($delivery->executionSummary?->outcome)->toBe(ExecutionOutcome::Completed)
        ->and($delivery->executionSummary?->result)->toBe($payload)
        ->and($delivery->processHandle->id())->toBe($handle->id())
        ->and($delivery->processHandle->hasCompleted())->toBeTrue()
        ->and($original->consumed_by)->toBe($wait->id);

    $duplicate = Chronicle::signalOnceAndProcess('reviewed', instanceId: $handle->id(), payload: [
        'items' => [1, 2],
        'review' => ['reviewer' => 7, 'approved' => true],
    ]);

    expect($duplicate->signalDeliveryOutcome)->toBe(SignalDeliveryOutcome::PreviouslyDelivered)
        ->and($duplicate->executionSummary?->outcome)->toBe(ExecutionOutcome::Skipped)
        ->and($duplicate->processHandle->hasCompleted())->toBeTrue()
        ->and($signals->sole()->getRawOriginal())->toBe($original->getRawOriginal());

    expect(fn () => Chronicle::signalOnceAndProcess('reviewed', process: $handle->type(), key: $handle->key(), payload: $payload))
        ->toThrow(ModelNotFoundException::class);
    expect(fn () => Chronicle::signalOnceAndProcess('other', instanceId: $handle->id()))
        ->toThrow(ModelNotFoundException::class);
});

it('rejects a conflicting signal without starting eligible work', function (mixed $conflictingPayload): void {
    $handle = launchExecutorProcess(fn (): string => 'ran');
    Chronicle::signal('reviewed', instanceId: $handle->id(), payload: ['items' => [1, 2], 'approved' => true]);
    $signals = JournalEntry::query()->where('entry_type', EntryType::Signal);
    $original = $signals->sole()->getRawOriginal();

    expect(fn () => Chronicle::signalOnceAndProcess('reviewed', instanceId: $handle->id(), payload: $conflictingPayload))
        ->toThrow(SignalConflictException::class);

    expect($signals->sole()->getRawOriginal())->toBe($original)
        ->and(ProcessInstance::query()->findOrFail($handle->id())->status)->toBe('pending');
})->with([
    'array order' => [['items' => [2, 1], 'approved' => true]],
    'scalar type' => [['items' => [1, 2], 'approved' => 1]],
    'payload type' => [fn (): LaunchPayload => new LaunchPayload(['items' => [1, 2], 'approved' => true])],
]);

it('distinguishes JSON objects from lists in duplicate payloads', function (): void {
    $handle = launchExecutorProcess(fn (): string => 'ran');
    Chronicle::signal('reviewed', instanceId: $handle->id(), payload: ['details' => (object) []]);

    expect(fn () => Chronicle::signalOnceAndProcess('reviewed', instanceId: $handle->id(), payload: ['details' => []]))
        ->toThrow(SignalConflictException::class);
});

it('can process a signal already recorded by signal even if later signals have the same name', function (): void {
    $handle = launchExecutorProcess(function (): Generator {
        $signal = yield Steps::awaitSignal('review', 'reviewed');

        return $signal->payload->value();
    });
    Chronicle::signal('reviewed', instanceId: $handle->id(), payload: 'first');
    Chronicle::signal('reviewed', instanceId: $handle->id(), payload: 'second');

    $delivery = Chronicle::signalOnceAndProcess('reviewed', instanceId: $handle->id(), payload: 'first');

    expect($delivery->signalDeliveryOutcome)->toBe(SignalDeliveryOutcome::PreviouslyDelivered)
        ->and($delivery->executionSummary?->result)->toBe('first')
        ->and(JournalEntry::query()->where('entry_type', EntryType::Signal)->count())->toBe(2);
});

it('buffers a signal while waiting for a different signal', function (): void {
    $handle = launchExecutorProcess(function (): Generator {
        yield Steps::awaitSignal('start-wait', 'started');
        $signal = yield Steps::awaitSignal('review', 'reviewed');

        return $signal->payload->value();
    });
    $executor = app(Executor::class);
    expect($executor->execute($handle)->outcome)->toBe(ExecutionOutcome::Suspended);

    $early = Chronicle::signalOnceAndProcess('reviewed', instanceId: $handle->id(), payload: true);
    expect($early->signalDeliveryOutcome)->toBe(SignalDeliveryOutcome::Delivered)
        ->and($early->executionSummary?->outcome)->toBe(ExecutionOutcome::Skipped)
        ->and($early->processHandle->isSuspended())->toBeTrue();

    $start = Chronicle::signalOnceAndProcess('started', instanceId: $handle->id());
    expect($start->executionSummary?->outcome)->toBe(ExecutionOutcome::Completed)
        ->and($start->executionSummary?->result)->toBeTrue();
});

it('shares the execution claim with the scheduler and queued workers', function (): void {
    $competitors = null;
    $handle = launchExecutorProcess(function () use (&$competitors): Generator {
        yield Steps::awaitSignal('review', 'reviewed');
        $running = ProcessInstance::query()->sole();
        $competitors = [
            $running->status,
            $running->claim_token !== null,
            app(Scheduler::class)->dispatchEligibleProcesses(),
            app(Executor::class)->execute($running->toHandle())->outcome,
        ];

        return 'finished';
    });
    expect(app(Executor::class)->execute($handle)->outcome)->toBe(ExecutionOutcome::Suspended);

    $delivery = Chronicle::signalOnceAndProcess('reviewed', instanceId: $handle->id());

    expect($competitors)->toBe(['running', true, 0, ExecutionOutcome::Skipped])
        ->and($delivery->executionSummary?->outcome)->toBe(ExecutionOutcome::Completed)
        ->and(app(Executor::class)->execute($handle)->outcome)->toBe(ExecutionOutcome::Skipped);
});

it('reports skipped when a queued worker advances the process after the signal commit', function (): void {
    $handle = launchExecutorProcess(function (): Generator {
        yield Steps::awaitSignal('review', 'reviewed');

        return 'finished';
    });
    $executor = app(Executor::class);
    expect($executor->execute($handle)->outcome)->toBe(ExecutionOutcome::Suspended);

    // Interleave a scheduler pass and queued execution before the inline claim.
    $competed = false;
    Event::listen(TransactionCommitted::class, function () use ($handle, $executor, &$competed): void {
        if ($competed) {
            return;
        }

        $competed = true;
        expect(app(Scheduler::class)->dispatchEligibleProcesses())->toBe(1)
            ->and($executor->execute($handle)->outcome)->toBe(ExecutionOutcome::Completed);
    });

    $delivery = Chronicle::signalOnceAndProcess('reviewed', instanceId: $handle->id());

    expect($delivery->signalDeliveryOutcome)->toBe(SignalDeliveryOutcome::Delivered)
        ->and($delivery->executionSummary?->outcome)->toBe(ExecutionOutcome::Skipped)
        ->and($delivery->processHandle->hasCompleted())->toBeTrue();
});

it('defers process execution until the outermost commit', function (): void {
    $transactionLevel = null;
    $handle = launchExecutorProcess(function () use (&$transactionLevel): string {
        $transactionLevel = DB::connection()->transactionLevel();

        return 'finished';
    });

    DB::transaction(function () use ($handle, &$transactionLevel): void {
        $delivery = DB::transaction(fn () => Chronicle::signalOnceAndProcess('reviewed', instanceId: $handle->id()));

        expect($delivery->signalDeliveryOutcome)->toBe(SignalDeliveryOutcome::Delivered)
            ->and($delivery->executionSummary)->toBeNull()
            ->and($transactionLevel)->toBeNull()
            ->and(ProcessInstance::query()->findOrFail($handle->id())->status)->toBe('pending');
    });

    expect($transactionLevel)->toBe(1)
        ->and(ProcessInstance::query()->findOrFail($handle->id())->status)->toBe('completed');
});

it('discards the signal and its execution callback on rollback', function (): void {
    $ran = false;
    $handle = launchExecutorProcess(function () use (&$ran): string {
        $ran = true;

        return 'finished';
    });

    DB::transaction(function () use ($handle): void {
        DB::beginTransaction();

        try {
            Chronicle::signalOnceAndProcess('reviewed', instanceId: $handle->id());
        } finally {
            DB::rollBack();
        }
    });

    expect($ran)->toBeFalse()
        ->and(ProcessInstance::query()->findOrFail($handle->id())->status)->toBe('pending')
        ->and(JournalEntry::query()->where('entry_type', EntryType::Signal)->exists())->toBeFalse();
});

it('keeps a committed signal when the process fails', function (): void {
    $handle = launchExecutorProcess(fn (): never => throw new RuntimeException('Review failed'));

    $delivery = Chronicle::signalOnceAndProcess('reviewed', instanceId: $handle->id());

    expect($delivery->signalDeliveryOutcome)->toBe(SignalDeliveryOutcome::Delivered)
        ->and($delivery->executionSummary?->outcome)->toBe(ExecutionOutcome::Failed)
        ->and($delivery->executionSummary?->error?->getMessage())->toBe('Review failed')
        ->and($delivery->processHandle->status())->toBe('failed')
        ->and(JournalEntry::query()->where('entry_type', EntryType::Signal)->sole()->step_key)->toBe('reviewed');
});
