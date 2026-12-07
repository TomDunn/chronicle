<?php

declare(strict_types=1);

namespace Faest\Chronicle;

use Carbon\CarbonImmutable;
use Faest\Chronicle\Contracts\Payload;
use Faest\Chronicle\Contracts\Process;
use Faest\Chronicle\Data\ArrayPayload;
use Faest\Chronicle\Data\AwaitSignalPayload;
use Faest\Chronicle\Data\CommonScalarPayload;
use Faest\Chronicle\Data\ExceptionPayload;
use Faest\Chronicle\Data\ExecutionSummary;
use Faest\Chronicle\Data\ProcessHandle;
use Faest\Chronicle\Data\WaitPayload;
use Faest\Chronicle\Enums\EntryType;
use Faest\Chronicle\Enums\ExecutionOutcome;
use Faest\Chronicle\Exceptions\ActivityException;
use Faest\Chronicle\Exceptions\CorruptJournalException;
use Faest\Chronicle\Exceptions\InvalidStepException;
use Faest\Chronicle\Exceptions\ReplayException;
use Faest\Chronicle\Exceptions\SignalTimeoutException;
use Faest\Chronicle\Models\JournalEntry;
use Faest\Chronicle\Models\ProcessInstance;
use Faest\Chronicle\Steps\ActivityStep;
use Faest\Chronicle\Steps\AwaitSignalStep;
use Faest\Chronicle\Steps\Step;
use Faest\Chronicle\Steps\WaitUntilStep;
use Generator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final class Executor
{
    public function __construct(
        private Chronicle $chronicle,
        private Steps $steps,
    ) {}

    public function execute(ProcessHandle $handle): ExecutionSummary
    {
        $process = $this->chronicle->resolveProcess($handle->type());

        // claim instance by generating a uuid
        $claim = Str::uuid()->toString();
        // do a conditional update on process instance where claim token is missing, active is true and status pending
        // and process instance equals the one on the handle. Attempt to set the claim
        // token to the generated uuid, the status to running, and the claim expiry as
        // now() + some fixed amount such as 5 minutes for now the expiry will be configured more in the future.
        $claimed = ProcessInstance::query()
            ->where('id', $handle->id)
            ->whereNull('claim_token')
            ->where('active', true)
            ->where('status', 'pending')
            ->update([
                'claim_token' => $claim,
                'claim_expires_at' => now()->addMinutes(5),
                'status' => 'running',
            ]);

        if (! $claimed) {
            return new ExecutionSummary($handle->id, ExecutionOutcome::Skipped);
        }

        try {
            // now start a transaction, do a read on the process instance again only selecting
            // a row matching the instance and with our claim token, lock the row for update.
            return DB::connection()->transaction(function () use ($handle, $claim, $process) {
                $instance = null;

                try {
                    $instance = ProcessInstance::query()
                        ->where('id', $handle->id)
                        ->where('claim_token', $claim)
                        ->lockForUpdate()
                        ->first();

                    // observe the result count, if 0, someone else stole the claim, we should not proceed.
                    // use similar execution summary as above to indicate that we effectively did nothing.
                    if (! $instance) {
                        return new ExecutionSummary($handle->id, ExecutionOutcome::Skipped);
                    }

                    return $this->executeInTransaction($instance, $claim, $process);
                } catch (Throwable $e) {
                    JournalEntry::query()->create([
                        'process_instance_id' => $handle->id(),
                        'description' => 'Exception caught while executing process',
                        'entry_type' => EntryType::ProcessFailure,
                        'payload_type' => ExceptionPayload::TYPE,
                        'payload' => ExceptionPayload::make($e),
                        'step_key' => 'process_error',
                    ]);

                    if ($instance) {
                        $instance->claim_token = null;
                        $instance->claim_expires_at = null;
                        $instance->suspended_until = null;
                        $instance->suspended_for_signals = null;
                        $instance->status = 'failed';
                        $instance->save();
                    }

                    return new ExecutionSummary($instance->id, ExecutionOutcome::Failed, error: $e);
                }
            });
        } catch (Throwable $e) {
            Log::error('Process execution transaction failed', [
                'exception' => $e,
                'process_instance_id' => $handle->id(),
            ]);

            ProcessInstance::query()
                ->where('id', $handle->id())
                ->where('claim_token', $claim)
                ->where('status', 'running')
                ->update([
                    'claim_token' => null,
                    'claim_expires_at' => null,
                    'status' => 'failed',
                ]);

            return new ExecutionSummary($handle->id(), ExecutionOutcome::Failed, error: $e);
        }
    }

    /**
     * @param  Process<Payload>  $process
     */
    public function executeInTransaction(ProcessInstance $instance, string $claim, Process $process): ExecutionSummary
    {
        // load the processes' non-signal, non activity_error, non process_error journal entries in ascending order by sequence.
        /** @var Collection<int, JournalEntry> $replayEntries */
        $replayEntries = JournalEntry::query()
            ->where('process_instance_id', $instance->id)
            ->whereNotIn('entry_type', [EntryType::ActivityError, EntryType::ProcessFailure, EntryType::Signal, EntryType::Resume])
            ->orderBy('sequence', 'asc')
            ->get();

        // load the processes' signals in ascending order in a separate collection. this is our "inbox"
        /** @var Collection<int, JournalEntry> $signalInbox */
        $signalInbox = JournalEntry::query()
            ->where('process_instance_id', $instance->id)
            ->where('entry_type', EntryType::Signal)
            ->orderBy('id', 'asc')
            ->get();

        /** @var JournalEntry|null $launchEntry- */
        $launchEntry = $replayEntries->shift();

        if (! $launchEntry || $launchEntry->entry_type !== EntryType::Launch) {
            throw new CorruptJournalException("Process Instance {$instance->id} is missing a Launch entry");
        }

        if ($this->stepHasUnresolvedProcessError($instance, $launchEntry)) {
            $instance->clearClaims()->clearSuspensionConditions()->failed()->save();

            return new ExecutionSummary($instance->id, ExecutionOutcome::Failed);
        }

        $launchPayload = $this->chronicle->deserializePayload($launchEntry->payload_type, $launchEntry->payload);

        try {
            $outcome = $process->run($launchPayload, $this->steps);

            if ($outcome instanceof Generator) {
                $outcome->valid();
            }
        } catch (Throwable $e) {
            $instance->clearClaims()->clearSuspensionConditions()->failed()->save();
            JournalEntry::query()->create([
                'process_instance_id' => $instance->id,
                'description' => 'Exception caught after launch but before first step/activity',
                'step_key' => $launchEntry->step_key,
                'payload_type' => ExceptionPayload::TYPE,
                'payload' => ExceptionPayload::make($e)->jsonSerialize(),
                'entry_type' => EntryType::ProcessFailure,
                'sequence' => $launchEntry->sequence,
            ]);

            return new ExecutionSummary($instance->id, ExecutionOutcome::Failed, error: $e);
        }

        $sequence = 0;
        $result = null;

        if ($outcome instanceof Generator) {
            while ($outcome->valid()) {
                /** @var JournalEntry|null $entry- */
                $entry = $replayEntries->shift();
                $step = $outcome->current();

                if (! $step instanceof Step) {
                    throw InvalidStepException::notAStep($instance->id);
                }

                if ($entry) {
                    // replaying
                    if ($entry->sequence !== $sequence + 1) {
                        throw ReplayException::invalidSequence($instance->id, $sequence + 1, $entry->sequence);
                    }

                    $sequence = $entry->sequence;

                    if ($step->stepKey !== $entry->step_key) {
                        throw ReplayException::stepMismatch($instance->id, $entry->step_key, $step->stepKey);
                    }

                    if ($this->stepHasUnresolvedProcessError($instance, $entry)) {
                        $instance->clearSuspensionConditions()
                            ->clearClaims()
                            ->failed()
                            ->save();

                        return new ExecutionSummary($instance->id, ExecutionOutcome::Failed);
                    }

                    if ($step->entryType === EntryType::Activity) {
                        if (! in_array($entry->entry_type, [EntryType::Activity, EntryType::ActivityFailed])) {
                            throw ReplayException::stepEntryTypeMismatch($instance->id, $entry->entry_type->value, $step->entryType->value);
                        }

                        if ($entry->entry_type === EntryType::ActivityFailed) {
                            $resume = JournalEntry::query()
                                ->where('process_instance_id', $instance->id)
                                ->where('entry_type', EntryType::Resume)
                                ->where('consumed_by', $entry->id)
                                ->first();

                            if (! $resume) {
                                $instance->suspended_until = null;
                                $instance->status = 'failed';
                                $instance->claim_token = null;
                                $instance->claim_expires_at = null;
                                $instance->save();

                                return new ExecutionSummary($instance->id, ExecutionOutcome::Failed);
                            } else {
                                continue;
                            }
                        }

                        /** @var Payload|ArrayPayload|CommonScalarPayload $payload */
                        $payload = $this->chronicle->deserializePayload($entry->payload_type, $entry->payload);

                        try {
                            $outcome->send(method_exists($payload, 'value') ? $payload->value() : $payload);
                        } catch (Throwable $e) {
                            $instance->clearClaims()->clearSuspensionConditions()->failed()->save();
                            JournalEntry::query()->create([
                                'process_instance_id' => $instance->id,
                                'description' => "Exception caught from process after resuming activity key={$step->stepKey} seq={$sequence}",
                                'step_key' => $step->stepKey,
                                'payload_type' => ExceptionPayload::TYPE,
                                'payload' => ExceptionPayload::make($e)->jsonSerialize(),
                                'entry_type' => EntryType::ProcessFailure,
                                'sequence' => $sequence,
                            ]);

                            return new ExecutionSummary($instance->id, ExecutionOutcome::Failed, $e);
                        }
                    } elseif ($step->entryType !== $entry->entry_type) {
                        throw ReplayException::stepEntryTypeMismatch($instance->id, $entry->entry_type->value, $step->entryType->value);
                    } elseif ($step->entryType === EntryType::Wait) {
                        $waitPayload = WaitPayload::fromPayload($entry->payload);

                        if ($waitPayload->hasPassed(now())) {
                            $outcome->send(null);
                        } else {
                            $instance->suspended_until = $waitPayload->until;
                            $instance->status = 'suspended';
                            $instance->claim_token = null;
                            $instance->claim_expires_at = null;
                            $instance->save();

                            return new ExecutionSummary($instance->id, ExecutionOutcome::Suspended);
                        }
                    } elseif ($step->entryType === EntryType::SignalWait && $step instanceof AwaitSignalStep) {
                        $summary = $this->awaitSignal($instance, $outcome, $entry, $step->signalName, $signalInbox);

                        if ($summary !== null) {
                            return $summary;
                        }
                    }
                } else {
                    // not replaying
                    $sequence++;

                    if ($step instanceof ActivityStep) {
                        $res = null;
                        $attempt = JournalEntry::getLastAttempt($instance->id, $step->stepKey, $sequence) + 1;

                        try {
                            $res = DB::connection()->transaction(function () use ($step, $instance, $sequence, $attempt) {
                                // load prior attempts by querying for activity_error
                                // entry types with the same step_key and sequence
                                // take the largest attempt number and increment it, that is our
                                // next attempt number. Otherwise this is attempt 1.
                                //
                                // wrap the callback invocation in try/catch
                                $this->validateRetryPolicy($instance->id, $step);
                                $activityResult = $step->invoke($instance->toHandle());

                                try {
                                    $activityResultPayload = $this->chronicle->toPayload($activityResult);
                                    $serliazedPayload = $activityResultPayload->jsonSerialize();
                                } catch (Throwable $e) {
                                    throw ActivityException::serializationError($instance->id, $step->stepKey, $e);
                                }

                                try {
                                    JournalEntry::query()->create([
                                        'process_instance_id' => $instance->id,
                                        'description' => $step->description,
                                        'payload' => $serliazedPayload,
                                        'payload_type' => $activityResultPayload->type(),
                                        'step_key' => $step->stepKey,
                                        'entry_type' => EntryType::Activity,
                                        'sequence' => $sequence,
                                        'attempt' => $attempt,
                                    ]);
                                } catch (Throwable $e) {
                                    throw ActivityException::persistanceError($instance->id, $step->stepKey, $e);
                                }

                                return $activityResult;
                            });
                        } catch (ActivityException $e) {
                            JournalEntry::query()->create([
                                'process_instance_id' => $instance->id,
                                'description' => $e->getMessage(),
                                'step_key' => $step->stepKey,
                                'payload_type' => ExceptionPayload::TYPE,
                                'payload' => ExceptionPayload::make($e->getPrevious() ?? $e)->jsonSerialize(),
                                'entry_type' => EntryType::ActivityError,
                                'sequence' => $sequence,
                                'attempt' => $attempt,
                            ]);

                            $instance->claim_token = null;
                            $instance->claim_expires_at = null;
                            $instance->suspended_until = null;
                            $instance->suspended_for_signals = null;
                            $instance->save();

                            if (! $e->isRetryable()) {
                                JournalEntry::query()->create([
                                    'process_instance_id' => $instance->id,
                                    'description' => 'Activity threw a non-retryable exception',
                                    'step_key' => $step->stepKey,
                                    'entry_type' => EntryType::ActivityFailed,
                                    'sequence' => $sequence,
                                ]);

                                $instance->status = 'failed';
                                $instance->save();

                                return new ExecutionSummary($instance->id, ExecutionOutcome::Failed, error: $e);
                            }

                            if ($step->maxAttempts <= $attempt) {
                                JournalEntry::query()->create([
                                    'process_instance_id' => $instance->id,
                                    'description' => 'Activity exhausted max attempts',
                                    'step_key' => $step->stepKey,
                                    'entry_type' => EntryType::ActivityFailed,
                                    'sequence' => $sequence,
                                ]);

                                $instance->status = 'failed';
                                $instance->save();

                                return new ExecutionSummary($instance->id, ExecutionOutcome::Failed, error: $e);
                            }

                            $instance->status = 'suspended';
                            $instance->suspended_until = now()
                                ->addMillis($step->backOffMillis[$attempt - 1])
                                ->addMillis(random_int(0, $step->jitterMillis ?? 0))
                                ->ceilSecond();
                            $instance->save();

                            return new ExecutionSummary($instance->id, ExecutionOutcome::RetryScheduled);
                        } catch (Throwable $e) {
                            JournalEntry::query()->create([
                                'process_instance_id' => $instance->id,
                                'description' => "Exception caught for activity {$step->stepKey}",
                                'step_key' => $step->stepKey,
                                'payload_type' => ExceptionPayload::TYPE,
                                'payload' => ExceptionPayload::make($e)->jsonSerialize(),
                                'entry_type' => EntryType::ProcessFailure,
                                'sequence' => $sequence,
                                'attempt' => $attempt,
                            ]);

                            $instance->claim_token = null;
                            $instance->claim_expires_at = null;
                            $instance->suspended_until = null;
                            $instance->suspended_for_signals = null;
                            $instance->status = 'failed';
                            $instance->save();

                            return new ExecutionSummary($instance->id, ExecutionOutcome::Failed, error: $e);
                        }

                        try {
                            $outcome->send($res);
                        } catch (Throwable $e) {
                            JournalEntry::query()->create([
                                'process_instance_id' => $instance->id,
                                'description' => 'Exception caught while executing process',
                                'step_key' => $step->stepKey,
                                'entry_type' => EntryType::ProcessFailure,
                                'payload_type' => ExceptionPayload::TYPE,
                                'payload' => ExceptionPayload::make($e)->jsonSerialize(),
                                'sequence' => $sequence,
                            ]);

                            $instance->claim_token = null;
                            $instance->claim_expires_at = null;
                            $instance->suspended_until = null;
                            $instance->suspended_for_signals = null;
                            $instance->status = 'failed';
                            $instance->save();

                            return new ExecutionSummary($instance->id, ExecutionOutcome::Failed, $e);
                        }
                    } elseif ($step instanceof WaitUntilStep) {
                        $waitPayload = WaitPayload::make($step->until);

                        JournalEntry::query()->create([
                            'process_instance_id' => $instance->id,
                            'description' => $step->description,
                            'payload' => $waitPayload->jsonSerialize(),
                            'payload_type' => $waitPayload->type(),
                            'step_key' => $step->stepKey,
                            'entry_type' => EntryType::Wait,
                            'sequence' => $sequence,
                        ]);

                        if (! $waitPayload->hasPassed(now())) {
                            $instance->claim_token = null;
                            $instance->claim_expires_at = null;
                            $instance->status = 'suspended';
                            $instance->suspended_until = $waitPayload->until;
                            $instance->save();

                            return new ExecutionSummary($instance->id, ExecutionOutcome::Suspended);
                        } else {
                            $outcome->send(null);
                        }
                    } elseif ($step instanceof AwaitSignalStep) {
                        $waitPayload = new AwaitSignalPayload($step->deadline);
                        $entry = JournalEntry::query()->create([
                            'process_instance_id' => $instance->id,
                            'description' => $step->description,
                            'step_key' => $step->stepKey,
                            'entry_type' => EntryType::SignalWait,
                            'sequence' => $sequence,
                            'payload_type' => $waitPayload->type(),
                            'payload' => $waitPayload->jsonSerialize(),
                        ]);

                        $summary = $this->awaitSignal($instance, $outcome, $entry, $step->signalName, $signalInbox);

                        if ($summary !== null) {
                            return $summary;
                        }
                    } else {
                        throw InvalidStepException::unknownStep($instance->id, $step);
                    }
                }
            }

            $result = $outcome->getReturn();
        } else {
            $result = $outcome;
        }

        if ($replayEntries->count()) {
            throw ReplayException::unexpectedEarlyReturn($instance->id);
        }

        $instance->claim_token = null;
        $instance->claim_expires_at = null;
        $instance->active = false;
        $instance->status = 'completed';
        $instance->result = $this->chronicle->serializePayload($result);
        $instance->save();

        return new ExecutionSummary($instance->id, ExecutionOutcome::Completed, $result);
        //
        // for now, activity and process error entries are treated as informational logs.
        //
        //
        // when/if the run call yields, check the yielded step descriptor, if the step_key matches:
        //   and its an activity - use the payload from the entry and do not invoke the callback. use a (TBD) payload registry
        //      to deserialize the payload into its corresponding class. TBD, we will have support for common scalars like int,
        //      string, datetime (Carbon or others), maybe UUID, etc... so that process author's do not have to write dumb
        //      wrappers around those common types - their activities can just return a Carbon, or a string, or a UUID. We
        //      will reserve forcing the adoption of Payload to more complicated types.
        //   and its a wait, check if the current time equals or greater than the "until" recorded in the internal wait payload associated with the entry.
        //      if not hangup, otherwise continue
        //   and its a wait signal, check if a matching signal exists in the journal, if so continue, otherwise hangup
        //      for signals check if the wait signal entry is already associated with a signal (consumed by)
        //      if the wait is not associated with any signals, but eligible signals exist, update the signals
        //      consumed by field to the id of the wait signal entry
        //
        // if there is a journal entry / step mimatch, throw a ReplayException.
        //
        // when there are no more journal entries, any yield step descriptor should create a journal entry.
        // For activities this means actually calling the callback and serializing the payload. Again, common scalars
        // will get special support so that process author's do not have dumb boilerplate to write.
        //
        // for wait and signal wait activities, we will have an internal payload type for them, so that we can
        // record when they are waiting until or what signals they are waiting for. If a new wait activity returns
        // an until that has already passed, just continue, that's weird but hey. If a new signal wait activity
        // indiciates it is waiting for a signal, and we have a matching unconsumed signal in the inbox, mark the
        // signal as consumed and continue without hanging up.
        //
        // when the process stops yielding and instead returns its result payload, the process is complete
        // the process can be marked as status completed and active false. an ExecutionSummary should be
        // returned with the result of the process. The result should be saved to process_instance.result field.
        // The claim fields should be cleared.
        // The transaction should be committed, ensure that the above updates and journal entries are recorded.
        //
        // if the execution ends due to blcoking because of waiting, must remain active and status goes to suspended.
        // if waiting until, that can be put into the suspended_until field of the process.
        // the suspended_for_signals can be populated if waiting for signals.
        // The claim fields should be cleared
        // Transaction should be committed ensure that these changes become visible and the lock is released.
        //
        // if at any point the process returns its result but there is still un-replayed journal entries, throw
        // a ReplayException.
        //
        // We must implement a three tier error handling strategy.
        //  - within the transaction, while executing an activity callback,
        //      we will wrap the activity callback in a another transaction (which becomes a savepoint)
        //      if an exception occurs (ex remote service failure)
        //      wrap the exception in a TBD exception called ActivityException and rethrow
        //      the savepoint will be rolled back at this point, meaning that any database within the activity
        //      callback is rolled back. Process/activity authors will need to be aware of idempotent behavior required
        //      when interacting with remote services. The save point should encompass calling the callback, serializing
        //      the result, and inserting the journal entry.
        //
        //  - within the whole scope of the transaction - if we catch an ActivityException, create an entry for activity_error
        //      otherwise create an entry for process_error. Mark the process instance as failed, clear the claims fields.
        //      commit transaction. This way any activity that we could record is, and the error is recorded too.
        //
        //  - immediately outside the transaction. catching an exception here means the transaction likely rolled back and
        //      could not be committed. The process status was not updated. We should attempt to at least put the process
        //      into a failed status. Log the exception in the application logs. Use a conditional write using our claim
        //      and status = running to set the status to failed and clear the claims. If the transaction did actually
        //      complete, then the status will not be running anymore and so the conditional write will have no effect.
        //
        //  There is more to do with errors - namely retry policies and recovery. I want to defer on that for now.
        //
        //
        // if a ReplayException is thrown, the instance should be marked as failed with the claim token and
        // claim expiry cleared. the process should remain active. the sys operator will need to make a fix
        // and then can flip any failed processes back to pending or suspended.
    }

    private function validateRetryPolicy(string|int $instanceId, ActivityStep $step): void
    {
        $invalidPolicy = fn (string $reason) => InvalidStepException::invalidRetryPolicy($instanceId, $step, $reason);

        if ($step->maxAttempts < 1) {
            throw $invalidPolicy('Max attempts must be at least 1.');
        }

        if ($step->maxAttempts - 1 !== count($step->backOffMillis ?? [])) {
            throw $invalidPolicy('Max attempt/backoff mismatch');
        }

        if ($step->retryByDefault && count($step->retryableExceptions)) {
            throw $invalidPolicy('A retry policy with retryByDefault and retryableExceptions is not allowed');
        }

        if ($step->backOffMillis !== null) {
            ksort($step->backOffMillis);
            $expectedIndex = 0;
            foreach ($step->backOffMillis as $i => $backOff) {
                if (! is_int($backOff) || $backOff < 0) {
                    throw $invalidPolicy("Invalid back off value [{$backOff}] - must be a non-negative int");
                }

                if ($i !== $expectedIndex) {
                    throw $invalidPolicy('Back off array must be zero indexed and not sparse');
                }

                $expectedIndex++;
            }
        }

        if (! is_null($step->jitterMillis) && $step->jitterMillis < 0) {
            throw $invalidPolicy("Invalid jitter [{$step->jitterMillis}] - must be non-negative");
        }
    }

    /**
     * @param  Generator<mixed, mixed, mixed, mixed>  $outcome
     * @param  Collection<int, JournalEntry>  $signalInbox
     */
    private function awaitSignal(
        ProcessInstance $instance,
        Generator $outcome,
        JournalEntry $wait,
        string $signalName,
        Collection $signalInbox,
    ): ?ExecutionSummary {
        $deadline = AwaitSignalPayload::fromPayload($wait->payload ?? [])->deadline;
        $signal = $signalInbox->firstWhere('consumed_by', $wait->id)
            ?? $signalInbox->first(static fn (JournalEntry $candidate): bool => $candidate->step_key === $signalName
                && $candidate->consumed_by === null
                && ($deadline === null || $candidate->recorded_at < $deadline));
        $now = now();

        if ($signal === null && ($deadline === null || $now < $deadline)) {
            // The scheduler polls in whole seconds. Keep the exact cutoff in the journal.
            $instance->suspended_until = $deadline === null
                ? null
                : CarbonImmutable::instance($deadline)->setTimezone($now->tzName)->ceilSecond();
            $instance->suspended_for_signals = [$signalName];
            $instance->clearClaims()->suspended()->save();

            return new ExecutionSummary($instance->id, ExecutionOutcome::Suspended);
        }

        $instance->clearSuspensionConditions();

        try {
            if ($signal === null) {
                $outcome->throw(SignalTimeoutException::signalTimeout($instance->id, $wait->step_key, $deadline));
            } else {
                $payload = $signal->payload;
                $signalPayload = $payload === null ? null : $this->chronicle->deserializePayload(
                    $signal->payload_type ?? throw new CorruptJournalException("Signal [{$signal->id}] is missing its payload type"),
                    $payload,
                );

                if ($signal->consumed_by === null) {
                    $signal->consumed_by = $wait->id;
                    $signal->save();
                }

                $outcome->send($signalPayload);
            }
        } catch (Throwable $e) {
            $instance->clearClaims()->clearSuspensionConditions()->failed()->save();
            JournalEntry::query()->create([
                'process_instance_id' => $instance->id,
                'description' => 'Exception caught while advancing a signal wait',
                'step_key' => $wait->step_key,
                'sequence' => $wait->sequence,
                'payload_type' => ExceptionPayload::TYPE,
                'payload' => ExceptionPayload::make($e)->jsonSerialize(),
                'entry_type' => EntryType::ProcessFailure,
            ]);

            return new ExecutionSummary($instance->id, ExecutionOutcome::Failed, error: $e);
        }

        return null;
    }

    private function stepHasUnresolvedProcessError(ProcessInstance $instance, JournalEntry $entry): bool
    {
        $processFailure = JournalEntry::query()
            ->where('process_instance_id', $instance->id)
            ->where('entry_type', EntryType::ProcessFailure)
            ->where('sequence', $entry->sequence)
            ->where('step_key', $entry->step_key)
            ->first();

        if ($processFailure) {
            $resumeProcessFailure = JournalEntry::query()
                ->where('process_instance_id', $instance->id)
                ->where('entry_type', EntryType::Resume)
                ->where('consumed_by', $processFailure->id)
                ->first();

            if (! $resumeProcessFailure) {
                return true;
            }
        }

        return false;
    }
}
