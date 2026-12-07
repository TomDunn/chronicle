<?php

declare(strict_types=1);

namespace Faest\Chronicle;

use Faest\Chronicle\Jobs\ExecuteProcess;
use Faest\Chronicle\Models\ProcessInstance;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use LogicException;

final class Scheduler
{
    public function run(int $dispatchBatchSize = 5, ?int $runUntilDispatchedAtLeast = null): void
    {
        $totalDispatches = 0;
        $noDispatchStreak = 0;

        while (true) {
            $dispatchCount = 0;
            $dispatchCount += $this->dispatchEligibleProcesses($dispatchBatchSize);
            $dispatchCount += $this->sweepExpiredExecutionClaims($dispatchBatchSize);

            if ($dispatchCount === 0) {
                $noDispatchStreak++;
            } else {
                $noDispatchStreak = 0;
            }

            $totalDispatches += $dispatchCount;

            if ($runUntilDispatchedAtLeast && $totalDispatches >= $runUntilDispatchedAtLeast) {
                return;
            }

            if ($noDispatchStreak) {
                $seconds = min(60, 2 ** min($noDispatchStreak - 1, 6));
                Sleep::for($seconds)->seconds();
            }
        }
    }

    public function dispatchEligibleProcesses(int $batchSize = 5): int
    {
        return DB::connection()->transaction(function () use ($batchSize) {
            $instances = ProcessInstance::query()
                ->where('active', true)
                ->whereNull('claim_token')
                ->where('status', 'suspended')
                ->where(function (Builder $query) {
                    $query
                        ->where(function (Builder $q) {
                            $q->whereNull('suspended_until')
                                ->whereNull('suspended_for_signals');
                        })
                        ->orWhere('suspended_until', '<=', now())
                        ->orWhereExists($this->matchUnconsumedSignal(...));
                })
                ->lock($this->claimLock())
                ->orderBy('id', 'asc')
                ->limit($batchSize)
                ->get();

            foreach ($instances as $instance) {
                $this->dispatchProcess($instance);
            }

            return $instances->count();
        });
    }

    public function sweepExpiredExecutionClaims(int $batchSize = 5): int
    {
        return DB::connection()->transaction(function () use ($batchSize) {
            $instances = ProcessInstance::query()
                ->where('active', true)
                ->where('status', 'running')
                ->whereNotNull('claim_token')
                ->where('claim_expires_at', '<=', now())
                ->orderBy('id', 'asc')
                ->limit($batchSize)
                ->lock($this->claimLock())
                ->get();

            foreach ($instances as $instance) {
                $this->dispatchProcess($instance);
            }

            return $instances->count();
        });
    }

    private function matchUnconsumedSignal(QueryBuilder $signals): void
    {
        $signals->selectRaw('1')
            ->from('process_journal_entry as signals')
            ->whereColumn('signals.process_instance_id', 'process_instance.id')
            ->where('signals.entry_type', 'signal')
            ->whereNull('signals.consumed_by');

        $driver = DB::connection()->getDriverName();

        if (str_contains($driver, 'db2')) {
            $signals->whereRaw(<<<'SQL'
                EXISTS (
                    SELECT 1
                    FROM JSON_TABLE(
                        process_instance.suspended_for_signals,
                        'lax $[*]' COLUMNS (signal_name VARCHAR(255) PATH 'lax $')
                    ) AS awaited
                    WHERE awaited.signal_name = signals.step_key
                )
                SQL);

            return;
        }

        $signalValue = match ($driver) {
            'sqlite' => 'signals.step_key',
            'pgsql' => 'to_jsonb(signals.step_key)',
            'mysql', 'mariadb' => 'JSON_QUOTE(signals.step_key)',
            default => throw new LogicException('Unsupported database driver'),
        };

        $signals->whereJsonContains('process_instance.suspended_for_signals', DB::raw($signalValue));
    }

    private function claimLock(): string
    {
        return str_contains(DB::connection()->getDriverName(), 'db2')
            ? 'FOR READ ONLY WITH RS USE AND KEEP EXCLUSIVE LOCKS SKIP LOCKED DATA'
            : 'FOR UPDATE SKIP LOCKED';
    }

    private function dispatchProcess(ProcessInstance $instance): void
    {
        $instance->claim_token = null;
        $instance->claim_expires_at = null;
        $instance->status = 'pending';
        $instance->save();
        ExecuteProcess::dispatch($instance)->beforeCommit();
    }
}
