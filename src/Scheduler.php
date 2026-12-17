<?php

declare(strict_types=1);

namespace Faest\Chronicle;

use Faest\Chronicle\Jobs\ExecuteProcess;
use Faest\Chronicle\Models\ProcessInstance;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;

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
                ->readyToResume()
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
