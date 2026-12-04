<?php

declare(strict_types=1);

use Carbon\Carbon;
use Faest\Chronicle\Chronicle;
use Faest\Chronicle\Contracts\HasRetryStatus;
use Faest\Chronicle\Contracts\Payload;
use Faest\Chronicle\Data\ArrayPayload;
use Faest\Chronicle\Data\ExceptionPayload;
use Faest\Chronicle\Data\ProcessHandle;
use Faest\Chronicle\Data\WaitPayload;
use Faest\Chronicle\Enums\EntryType;
use Faest\Chronicle\Enums\ExecutionOutcome;
use Faest\Chronicle\Exceptions\ChronicleException;
use Faest\Chronicle\Exceptions\InvalidStepException;
use Faest\Chronicle\Exceptions\ReplayException;
use Faest\Chronicle\Executor;
use Faest\Chronicle\Jobs\ExecuteProcess;
use Faest\Chronicle\Models\JournalEntry;
use Faest\Chronicle\Models\ProcessInstance;
use Faest\Chronicle\Scheduler;
use Faest\Chronicle\Steps;
use Faest\Chronicle\Tests\Fixtures\ExecutorProcess;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\travelTo;

require_once __DIR__.'/../Support/ExecutorFixtures.php';

beforeEach(function (): void {
    travelTo(Carbon::parse('2026-11-06 12:00:00'));
    Queue::fake();
});

/** @param array<string, mixed> $attributes */
function recordRetryEntry(ProcessHandle $handle, EntryType $type, string $key, ?int $sequence = null, array $attributes = []): JournalEntry
{
    if (in_array($type, [EntryType::ActivityFailed, EntryType::ProcessFailure], true)) {
        $attributes = [
            'payload_type' => ExceptionPayload::TYPE,
            'payload' => ExceptionPayload::make(new RuntimeException('Recorded failure'))->jsonSerialize(),
            ...$attributes,
        ];
    }

    return JournalEntry::query()->create([
        'process_instance_id' => $handle->id(),
        'entry_type' => $type,
        'step_key' => $key,
        'sequence' => $sequence,
        ...$attributes,
    ]);
}

describe('retry policy', function (): void {
    it('rejects an invalid backoff or jitter before invoking a successful callback', function (int $maxAttempts, array $backOffMillis, int $jitterMillis): void {
        $calls = 0;
        $handle = launchExecutorProcess(function () use (&$calls, $maxAttempts, $backOffMillis, $jitterMillis): Generator {
            return yield Steps::activity('work', function () use (&$calls): array {
                $calls++;

                return ['done' => true];
            })->retryPolicy(maxAttempts: $maxAttempts, backOffMillis: $backOffMillis, retryableExceptions: [], retryByDefault: false, jitterMillis: $jitterMillis);
        });

        $summary = app(Executor::class)->execute($handle);

        expect($summary->outcome)->toBe(ExecutionOutcome::Failed)
            ->and($summary->error)->toBeInstanceOf(InvalidStepException::class)
            ->and($calls)->toBe(0);
    })->with([
        'too few delays' => [3, [1000], 0],
        'too many delays' => [1, [1000], 0],
        'zero attempts' => [0, [], 0],
        'sparse delays' => [2, [1 => 1000], 0],
        'negative backoff' => [2, [-1000], 0],
        'non-integer backoff' => [2, [1.5], 0],
        'negative jitter' => [2, [1000], -1],
    ]);

    it('rejects an exception allowlist combined with retry by default', function (): void {
        $handle = launchExecutorProcess(function (): Generator {
            return yield Steps::activity('work', fn (): array => ['done' => true])->retryPolicy(
                maxAttempts: 2,
                backOffMillis: [1000],
                retryableExceptions: [RuntimeException::class],
                retryByDefault: true,
                jitterMillis: 0,
            );
        });

        $summary = app(Executor::class)->execute($handle);

        expect($summary->outcome)->toBe(ExecutionOutcome::Failed)
            ->and($summary->error)->toBeInstanceOf(ChronicleException::class)
            ->and($summary->error->isRetryable())->toBeFalse()
            ->and(JournalEntry::query()->where('entry_type', EntryType::Activity)->exists())->toBeFalse();
    });

    it('classifies callback exceptions in policy precedence order', function (?bool $retryStatus, array $allowed, bool $retryByDefault, bool $retries): void {
        $exception = $retryStatus === null
            ? new UnexpectedValueException('Callback failed')
            : new class($retryStatus) extends UnexpectedValueException implements HasRetryStatus
            {
                public function __construct(private readonly bool $retryStatus)
                {
                    parent::__construct('Callback failed');
                }

                public function isRetryable(): bool
                {
                    return $this->retryStatus;
                }
            };

        $handle = launchExecutorProcess(function () use ($exception, $allowed, $retryByDefault): Generator {
            return yield Steps::activity('work', fn (): never => throw $exception)->retryPolicy(
                maxAttempts: 2,
                backOffMillis: [1000],
                retryableExceptions: $allowed,
                retryByDefault: $retryByDefault,
                jitterMillis: 0,
            );
        });

        app(Executor::class)->execute($handle);

        $error = JournalEntry::query()->where('entry_type', EntryType::ActivityError)->sole();
        expect(ProcessInstance::query()->sole()->status)->toBe($retries ? 'suspended' : 'failed')
            ->and(JournalEntry::query()->where('entry_type', EntryType::ActivityFailed)->count())->toBe($retries ? 0 : 1)
            ->and($error->description)->toBe('Exception caught while running activity "work" in instance '.$handle->id())
            ->and($error->payload['exceptionMessage'])->toBe('Callback failed');
    })->with([
        'retry status opts in despite a nonmatching list' => [true, [LogicException::class], false, true],
        'retry status opts out despite a matching list' => [false, [RuntimeException::class], false, false],
        'retry status opts out despite a retryable default' => [false, [], true, false],
        'allowlist includes subclasses' => [null, [RuntimeException::class], false, true],
        'unlisted error' => [null, [LogicException::class], false, false],
        'unclassified error can retry by default' => [null, [], true, true],
        'unclassified error fails by default' => [null, [], false, false],
    ]);
})->group('retry-policy');

describe('automatic activity retries', function (): void {
    it('records attempt one on success without an explicit retry policy', function (): void {
        $handle = launchExecutorProcess(function (): Generator {
            return yield Steps::activity('work', fn (): array => ['done' => true]);
        });

        $summary = app(Executor::class)->execute($handle);
        $entry = JournalEntry::query()->where('entry_type', EntryType::Activity)->sole();

        expect($summary->outcome)->toBe(ExecutionOutcome::Completed)
            ->and($entry->sequence)->toBe(1)
            ->and($entry->attempt)->toBe(1);
    });

    it('ends a retryable callback failure after one attempt without an explicit policy', function (): void {
        $failure = new class('Unavailable') extends RuntimeException implements HasRetryStatus
        {
            public function isRetryable(): bool
            {
                return true;
            }
        };
        $handle = launchExecutorProcess(function () use ($failure): Generator {
            return yield Steps::activity('work', fn (): never => throw $failure);
        });

        $summary = app(Executor::class)->execute($handle);
        $error = JournalEntry::query()->where('entry_type', EntryType::ActivityError)->sole();

        expect($summary->outcome)->toBe(ExecutionOutcome::Failed)
            ->and(ProcessInstance::query()->sole()->suspended_until)->toBeNull()
            ->and($error->attempt)->toBe(1)
            ->and($error->sequence)->toBe(1)
            ->and(JournalEntry::query()->where('entry_type', EntryType::ActivityFailed)->exists())->toBeTrue();
    });

    it('rounds retry deadlines up, ignores stale signal waits, and records successive attempts at one sequence', function (): void {
        travelTo(Carbon::parse('2026-11-06 12:00:00.100'));
        $calls = 0;
        $handle = launchExecutorProcess(function () use (&$calls): Generator {
            yield Steps::awaitSignal('approval', 'approved');

            return yield Steps::activity('work', function () use (&$calls): array {
                if (++$calls < 3) {
                    throw new RuntimeException('Temporarily unavailable');
                }

                return ['done' => true];
            })->retryPolicy(maxAttempts: 3, backOffMillis: [500, 2000], retryableExceptions: [], retryByDefault: true, jitterMillis: 0);
        });
        $executor = app(Executor::class);
        $scheduler = app(Scheduler::class);

        $executor->execute($handle);
        $firstSignal = recordExecutorSignal($handle, 'approved');
        $extraSignal = recordExecutorSignal($handle, 'approved');
        expect($scheduler->dispatchEligibleProcesses())->toBe(1);
        $executor->execute($handle);

        $instance = ProcessInstance::query()->sole();
        expect($instance->status)->toBe('suspended')
            ->and($instance->suspended_for_signals)->toBeNull()
            ->and($instance->suspended_until?->format('H:i:s.u'))->toBe('12:00:01.000000')
            ->and($instance->claim_token)->toBeNull()
            ->and($instance->claim_expires_at)->toBeNull()
            ->and($calls)->toBe(1)
            ->and($firstSignal->fresh()->consumed_by)->not->toBeNull()
            ->and($extraSignal->fresh()->consumed_by)->toBeNull()
            ->and($scheduler->dispatchEligibleProcesses())->toBe(0);

        travelTo(Carbon::parse('2026-11-06 12:00:01'));
        expect($scheduler->dispatchEligibleProcesses())->toBe(1);
        $executor->execute($handle);

        expect($instance->fresh()->suspended_until?->format('H:i:s.u'))->toBe('12:00:03.000000')
            ->and($calls)->toBe(2)
            ->and($scheduler->dispatchEligibleProcesses())->toBe(0);

        travelTo(Carbon::parse('2026-11-06 12:00:03'));
        expect($scheduler->dispatchEligibleProcesses())->toBe(1);
        $summary = $executor->execute($handle);

        $errors = JournalEntry::query()->where('entry_type', EntryType::ActivityError)->orderBy('attempt')->get();
        $success = JournalEntry::query()->where('entry_type', EntryType::Activity)->sole();
        expect($summary->outcome)->toBe(ExecutionOutcome::Completed)
            ->and($summary->result)->toBe(['done' => true])
            ->and($calls)->toBe(3)
            ->and($errors->pluck('step_key')->all())->toBe(['work', 'work'])
            ->and($errors->pluck('sequence')->all())->toBe([2, 2])
            ->and($errors->pluck('attempt')->all())->toBe([1, 2])
            ->and($success->sequence)->toBe(2)
            ->and($success->attempt)->toBe(3)
            ->and(JournalEntry::query()->where('entry_type', EntryType::ActivityFailed)->exists())->toBeFalse();
        Queue::assertPushed(ExecuteProcess::class, 4);
    });

    it('rolls back callback writes before retrying a rejected success journal insert', function (): void {
        createExecutorEffectsTable();
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER reject_retry_activity_result
            BEFORE INSERT ON process_journal_entry
            WHEN NEW.entry_type = 'activity'
            BEGIN
                SELECT RAISE(ABORT, 'Result write failed');
            END
            SQL);
        $handle = launchExecutorProcess(function (): Generator {
            return yield Steps::activity('persist-result', function (): array {
                DB::table('executor_effects')->insert(['name' => 'saved']);

                return ['done' => true];
            })->retryPolicy(maxAttempts: 2, backOffMillis: [1000], retryableExceptions: [], retryByDefault: false, jitterMillis: 0);
        });
        $executor = app(Executor::class);

        $executor->execute($handle);

        expect(ProcessInstance::query()->sole()->status)->toBe('suspended')
            ->and(DB::table('executor_effects')->count())->toBe(0)
            ->and(JournalEntry::query()->where('entry_type', EntryType::ActivityError)->sole()->attempt)->toBe(1);

        DB::unprepared('DROP TRIGGER reject_retry_activity_result');
        travelTo(Carbon::parse('2026-11-06 12:00:01'));
        expect(app(Scheduler::class)->dispatchEligibleProcesses())->toBe(1);

        expect($executor->execute($handle)->result)->toBe(['done' => true])
            ->and(DB::table('executor_effects')->pluck('name')->all())->toBe(['saved'])
            ->and(JournalEntry::query()->where('entry_type', EntryType::Activity)->sole()->attempt)->toBe(2);
    });

    it('keeps the rounded deadline within the configured jitter window', function (): void {
        travelTo(Carbon::parse('2026-11-06 12:00:00.250'));
        $handle = launchExecutorProcess(function (): Generator {
            return yield Steps::activity('work', fn (): never => throw new RuntimeException('Unavailable'))->retryPolicy(
                maxAttempts: 2,
                backOffMillis: [1000],
                retryableExceptions: [],
                retryByDefault: true,
                jitterMillis: 1000,
            );
        });

        app(Executor::class)->execute($handle);

        $instance = ProcessInstance::query()->sole();
        expect($instance->status)->toBe('suspended')
            ->and($instance->suspended_until?->format('H:i:s.u'))->toBeIn(['12:00:02.000000', '12:00:03.000000']);
    });

    it('rolls back a serialization error and fails without retrying even with a retryable default', function (): void {
        createExecutorEffectsTable();
        $handle = launchExecutorProcess(function (): Generator {
            return yield Steps::activity('serialize-result', function (): Payload {
                DB::table('executor_effects')->insert(['name' => 'discarded']);

                return new class implements Payload
                {
                    public static function type(): string
                    {
                        return 'unserializable-retry-test';
                    }

                    public static function fromPayload(array $data): static
                    {
                        return new self;
                    }

                    public function jsonSerialize(): array
                    {
                        throw new RuntimeException('Result serialization failed');
                    }
                };
            })->retryPolicy(maxAttempts: 2, backOffMillis: [1000], retryableExceptions: [], retryByDefault: true, jitterMillis: 0);
        });

        $summary = app(Executor::class)->execute($handle);

        $error = JournalEntry::query()->where('entry_type', EntryType::ActivityError)->sole();
        expect($summary->outcome)->toBe(ExecutionOutcome::Failed)
            ->and(DB::table('executor_effects')->count())->toBe(0)
            ->and(JournalEntry::query()->where('entry_type', EntryType::ActivityFailed)->sole()->step_key)->toBe('serialize-result')
            ->and($error->description)->toBe('Serialization error on step [serialize-result]')
            ->and($error->payload['exceptionType'])->toBe(RuntimeException::class)
            ->and($error->payload['exceptionMessage'])->toBe('Result serialization failed');
    });
})->group('retry-execution');

describe('failure replay', function (): void {
    it('keeps a failed activity blocked without a resume linked to its failure', function (): void {
        $calls = 0;
        $handle = launchExecutorProcess(function () use (&$calls): Generator {
            return yield Steps::activity('work', function () use (&$calls): array {
                $calls++;

                return ['done' => true];
            });
        });
        recordRetryEntry($handle, EntryType::ActivityFailed, 'work', 1);
        recordRetryEntry($handle, EntryType::Resume, 'resume');

        $summary = app(Executor::class)->execute($handle);
        $instance = ProcessInstance::query()->sole();

        expect($summary->outcome)->toBe(ExecutionOutcome::Failed)
            ->and($instance->status)->toBe('failed')
            ->and($instance->claim_token)->toBeNull()
            ->and($instance->claim_expires_at)->toBeNull()
            ->and($calls)->toBe(0)
            ->and(JournalEntry::query()->where('entry_type', EntryType::ProcessFailure)->count())->toBe(0);
    });

    it('rejects an activity failure at the wrong replay position or for the wrong step', function (string $key, int $sequence, bool $yieldsActivity): void {
        $handle = launchExecutorProcess(function () use ($yieldsActivity): Generator {
            yield $yieldsActivity
                ? Steps::activity('work', fn (): array => ['done' => true])
                : Steps::waitUntil('work', now());

            return ['done' => true];
        });
        $failure = recordRetryEntry($handle, EntryType::ActivityFailed, $key, $sequence);
        recordRetryEntry($handle, EntryType::Resume, 'resume', attributes: ['consumed_by' => $failure->id]);

        $summary = app(Executor::class)->execute($handle);

        expect($summary->outcome)->toBe(ExecutionOutcome::Failed)
            ->and($summary->error)->toBeInstanceOf(ReplayException::class)
            ->and(JournalEntry::query()->where('entry_type', EntryType::Activity)->exists())->toBeFalse();
    })->with([
        'wrong key' => ['another-step', 1, true],
        'wrong sequence' => ['work', 2, true],
        'not an activity' => ['work', 1, false],
    ]);

    it('reuses a saved success after replaying a resumed activity failure', function (): void {
        $calls = 0;
        $handle = launchExecutorProcess(function () use (&$calls): Generator {
            return yield Steps::activity('work', function () use (&$calls): array {
                $calls++;

                return ['unexpected' => true];
            });
        });
        $failure = recordRetryEntry($handle, EntryType::ActivityFailed, 'work', 1);
        recordRetryEntry($handle, EntryType::Resume, 'resume', attributes: ['consumed_by' => $failure->id]);
        $success = recordRetryEntry($handle, EntryType::Activity, 'work', 2, [
            'attempt' => 1,
            'payload_type' => ArrayPayload::type(),
            'payload' => ['saved' => true],
        ]);

        $summary = app(Executor::class)->execute($handle);

        expect($summary->outcome)->toBe(ExecutionOutcome::Completed)
            ->and($summary->result)->toBe(['saved' => true])
            ->and($calls)->toBe(0)
            ->and(JournalEntry::query()->where('entry_type', EntryType::Activity)->sole()->id)->toBe($success->id);
    });

    it('checks launch failures before entering the process body', function (bool $yieldsActivity): void {
        $calls = 0;
        $handler = $yieldsActivity
            ? function () use (&$calls): Generator {
                $calls++;

                return yield Steps::activity('work', fn (): array => ['done' => true]);
            }
        : function () use (&$calls): array {
            $calls++;

            return ['done' => true];
        };
        $handle = launchExecutorProcess($handler);
        $launch = JournalEntry::query()->sole();
        recordRetryEntry($handle, EntryType::ProcessFailure, $launch->step_key, $launch->sequence);

        $summary = app(Executor::class)->execute($handle);

        expect($summary->outcome)->toBe(ExecutionOutcome::Failed)
            ->and($calls)->toBe(0)
            ->and(ProcessInstance::query()->sole()->status)->toBe('failed');
    })->with(['plain process' => [false], 'generator' => [true]]);

    it('checks an unresumed process failure before sending a saved step result', function (EntryType $type): void {
        $continued = 0;
        $deadline = now()->subSecond();
        $handle = launchExecutorProcess(function () use (&$continued, $type, $deadline): Generator {
            yield match ($type) {
                EntryType::Activity => Steps::activity('checkpoint', fn (): array => ['done' => true]),
                EntryType::Wait => Steps::waitUntil('checkpoint', $deadline),
                EntryType::SignalWait => Steps::awaitSignal('checkpoint', 'approved'),
            };
            $continued++;

            return ['done' => true];
        });
        $payload = match ($type) {
            EntryType::Activity => ArrayPayload::make(['done' => true]),
            EntryType::Wait => WaitPayload::make($deadline),
            EntryType::SignalWait => null,
        };
        $checkpoint = recordRetryEntry($handle, $type, 'checkpoint', 1, [
            'attempt' => $type === EntryType::Activity ? 1 : null,
            'payload_type' => $payload?->type(),
            'payload' => $payload?->jsonSerialize(),
        ]);

        if ($type === EntryType::SignalWait) {
            recordExecutorSignal($handle, 'approved')->update(['consumed_by' => $checkpoint->id]);
        }
        $failure = recordRetryEntry($handle, EntryType::ProcessFailure, 'checkpoint', 1);
        $executor = app(Executor::class);

        expect($executor->execute($handle)->outcome)->toBe(ExecutionOutcome::Failed)
            ->and($continued)->toBe(0)
            ->and(ProcessInstance::query()->sole()->status)->toBe('failed');

        recordRetryEntry($handle, EntryType::Resume, 'resume', attributes: ['consumed_by' => $failure->id]);
        ProcessInstance::query()->sole()->update(['status' => 'pending']);

        expect($executor->execute($handle)->outcome)->toBe(ExecutionOutcome::Completed)
            ->and($continued)->toBe(1);
    })->with([EntryType::Activity, EntryType::Wait, EntryType::SignalWait]);

    it('records a new process failure at the step being replayed when the body throws again', function (): void {
        $handle = launchExecutorProcess(function (): Generator {
            yield Steps::activity('saved', fn (): never => throw new LogicException('Saved activity ran again'));

            throw new RuntimeException('Process still failing');
        });
        recordRetryEntry($handle, EntryType::Activity, 'saved', 1, [
            'attempt' => 1,
            'payload_type' => ArrayPayload::type(),
            'payload' => ['done' => true],
        ]);
        $old = recordRetryEntry($handle, EntryType::ProcessFailure, 'saved', 1);
        recordRetryEntry($handle, EntryType::Resume, 'resume', attributes: ['consumed_by' => $old->id]);

        $summary = app(Executor::class)->execute($handle);
        $failure = JournalEntry::query()->where('entry_type', EntryType::ProcessFailure)->whereKeyNot($old->id)->sole();

        expect($summary->outcome)->toBe(ExecutionOutcome::Failed)
            ->and($failure->step_key)->toBe('saved')
            ->and($failure->sequence)->toBe(1)
            ->and($failure->payload['exceptionMessage'])->toBe('Process still failing')
            ->and(JournalEntry::query()->where('entry_type', EntryType::ActivityError)->count())->toBe(0);
    });
})->group('retry-replay');

describe('operator resume', function (): void {
    it('resumes the addressed instance from Artisan', function (bool $byId): void {
        $handle = launchExecutorProcess(fn (): array => ['done' => true]);
        $instance = ProcessInstance::query()->findOrFail($handle->id());
        $instance->update(['status' => 'failed']);
        $failure = recordRetryEntry($handle, EntryType::ActivityFailed, 'work', 1);

        $historical = ProcessInstance::query()->create([
            'process_type' => $handle->type(),
            'key' => $handle->key(),
            'status' => 'completed',
            'active' => false,
            'document' => [],
        ]);

        $address = $byId
            ? ['--id' => $handle->id()]
            : ['--process' => $handle->type(), '--key' => $handle->key()];

        $this->artisan('chronicle:resume', $address)
            ->expectsOutputToContain($handle->id())
            ->assertSuccessful();

        $resume = JournalEntry::query()->where('entry_type', EntryType::Resume)->sole();

        expect($instance->refresh()->status)->toBe('suspended')
            ->and($resume->process_instance_id)->toBe($handle->id())
            ->and($resume->consumed_by)->toBe($failure->id)
            ->and($historical->refresh()->status)->toBe('completed');
    })->with(['instance ID' => [true], 'process and key' => [false]]);

    it('reports invalid or missing resume targets from Artisan', function (array $address, string $message, int $exitCode): void {
        $this->artisan('chronicle:resume', $address)
            ->expectsOutput($message)
            ->assertExitCode($exitCode);
    })->with([
        'incomplete address' => [['--key' => 'missing'], 'Supply --id or both --process and --key.', 2],
        'conflicting addresses' => [['--id' => 'missing', '--process' => 'executor-test', '--key' => 'missing'], 'Supply --id or both --process and --key.', 2],
        'unknown ID' => [['--id' => 'missing'], 'No process instance matches that address.', 1],
        'unknown key' => [['--process' => 'executor-test', '--key' => 'missing'], 'No process instance matches that address.', 1],
    ]);

    it('does nothing when only a different instance has a failure to resume', function (): void {
        $handle = launchExecutorProcess(fn (): array => ['done' => true]);
        $chronicle = app(Chronicle::class);
        $other = $chronicle->launch(ExecutorProcess::class, [], 'another-instance');
        ProcessInstance::query()->whereKey($other->id())->update(['status' => 'failed']);
        recordRetryEntry($other, EntryType::ActivityFailed, 'work', 1);

        $chronicle->resume($handle->id());

        expect(ProcessInstance::query()->findOrFail($handle->id())->status)->toBe('pending')
            ->and(ProcessInstance::query()->findOrFail($other->id())->status)->toBe('failed')
            ->and(JournalEntry::query()->where('entry_type', EntryType::Resume)->exists())->toBeFalse();
    });

    it('links the unresolved failure regardless of journal order and ignores a duplicate resume', function (EntryType $type): void {
        $handle = launchExecutorProcess(fn (): array => ['done' => true]);
        $instance = ProcessInstance::query()->sole();
        $instance->update([
            'status' => 'failed',
            'suspended_until' => now()->addHour(),
            'suspended_for_signals' => ['stale-signal'],
        ]);
        $launch = JournalEntry::query()->sole();
        $old = recordRetryEntry($handle, EntryType::ProcessFailure, $launch->step_key, 0, [
            'id' => '7zzzzzzzzzzzzzzzzzzzzzzzzz',
            'recorded_at' => now()->addHour(),
        ]);
        recordRetryEntry($handle, EntryType::Resume, 'resume', attributes: ['consumed_by' => $old->id]);
        $current = $type === EntryType::ProcessFailure
            ? recordRetryEntry($handle, $type, $launch->step_key, 0)
            : recordRetryEntry($handle, $type, 'work', 1);
        $chronicle = app(Chronicle::class);

        $chronicle->resume($handle->id());
        $chronicle->resume($handle->id());

        $instance->refresh();
        expect($instance->status)->toBe('suspended')
            ->and($instance->suspended_until)->toBeNull()
            ->and($instance->suspended_for_signals)->toBeNull()
            ->and(JournalEntry::query()->where('entry_type', EntryType::Resume)->count())->toBe(2)
            ->and(JournalEntry::query()->where('entry_type', EntryType::Resume)->where('consumed_by', $current->id)->count())->toBe(1)
            ->and(app(Scheduler::class)->dispatchEligibleProcesses())->toBe(1);
    })->with([EntryType::ActivityFailed, EntryType::ProcessFailure]);

    it('rolls back the resume marker when the instance cannot be suspended', function (): void {
        $handle = launchExecutorProcess(fn (): array => ['done' => true]);
        $instance = ProcessInstance::query()->sole();
        $instance->update(['status' => 'failed']);
        $failure = recordRetryEntry($handle, EntryType::ActivityFailed, 'work', 1);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER reject_resume_status
            BEFORE UPDATE OF status ON process_instance
            WHEN NEW.status = 'suspended'
            BEGIN
                SELECT RAISE(ABORT, 'Resume status update failed');
            END
            SQL);
        $chronicle = app(Chronicle::class);

        try {
            $chronicle->resume($handle->id());
        } catch (QueryException) {
            // The journal and instance state are observable even if the database error propagates.
        }

        expect($instance->fresh()->status)->toBe('failed')
            ->and(JournalEntry::query()->where('entry_type', EntryType::Resume)->exists())->toBeFalse();

        DB::unprepared('DROP TRIGGER reject_resume_status');
        $chronicle->resume($handle->id());

        expect($instance->fresh()->status)->toBe('suspended')
            ->and(JournalEntry::query()->where('entry_type', EntryType::Resume)->sole()->consumed_by)->toBe($failure->id);
    });

    it('anchors a failure before the first yield to the launch entry', function (): void {
        $handle = launchExecutorProcess(fn (): never => throw new RuntimeException('Startup failed'));
        $launch = JournalEntry::query()->sole();

        $summary = app(Executor::class)->execute($handle);
        $failure = JournalEntry::query()->where('entry_type', EntryType::ProcessFailure)->sole();

        expect($summary->outcome)->toBe(ExecutionOutcome::Failed)
            ->and($failure->step_key)->toBe($launch->step_key)
            ->and($failure->sequence)->toBe(0)
            ->and($failure->payload['exceptionMessage'])->toBe('Startup failed');
    });

    it('exhausts an activity and starts a fresh budget that survives subsequent automatic retries', function (): void {
        $calls = 0;
        $handle = launchExecutorProcess(function () use (&$calls): Generator {
            return yield Steps::activity('work', function () use (&$calls): array {
                if (++$calls < 4) {
                    throw new RuntimeException('Unavailable');
                }

                return ['done' => true];
            })->retryPolicy(maxAttempts: 2, backOffMillis: [1000], retryableExceptions: [], retryByDefault: true, jitterMillis: 0);
        });
        $executor = app(Executor::class);
        $scheduler = app(Scheduler::class);

        $executor->execute($handle);
        travelTo(Carbon::parse('2026-11-06 12:00:01'));
        expect($scheduler->dispatchEligibleProcesses())->toBe(1);
        expect($executor->execute($handle)->outcome)->toBe(ExecutionOutcome::Failed);

        $failure = JournalEntry::query()->where('entry_type', EntryType::ActivityFailed)->sole();
        expect($failure->step_key)->toBe('work')
            ->and($failure->sequence)->toBe(1)
            ->and($calls)->toBe(2)
            ->and($scheduler->dispatchEligibleProcesses())->toBe(0);

        app(Chronicle::class)->resume($handle->id());
        expect($scheduler->dispatchEligibleProcesses())->toBe(1);
        $executor->execute($handle);

        $instance = ProcessInstance::query()->sole();
        expect($instance->status)->toBe('suspended')
            ->and($calls)->toBe(3)
            ->and($scheduler->dispatchEligibleProcesses())->toBe(0);

        travelTo(Carbon::parse('2026-11-06 12:00:02'));
        expect($scheduler->dispatchEligibleProcesses())->toBe(1);
        $summary = $executor->execute($handle);

        $errors = JournalEntry::query()->where('entry_type', EntryType::ActivityError)->orderBy('sequence')->orderBy('attempt')->get();
        $success = JournalEntry::query()->where('entry_type', EntryType::Activity)->sole();
        expect($summary->outcome)->toBe(ExecutionOutcome::Completed)
            ->and($summary->result)->toBe(['done' => true])
            ->and($errors->pluck('sequence')->all())->toBe([1, 1, 2])
            ->and($errors->pluck('attempt')->all())->toBe([1, 2, 1])
            ->and($success->sequence)->toBe(2)
            ->and($success->attempt)->toBe(2)
            ->and($calls)->toBe(4);
    });
})->group('retry-resume');
