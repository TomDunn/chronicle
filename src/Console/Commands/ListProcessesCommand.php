<?php

declare(strict_types=1);

namespace Chronicle\Process\Console\Commands;

use Chronicle\Process\Models\JournalEntry;
use Chronicle\Process\Models\ProcessInstance;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;

final class ListProcessesCommand extends Command
{
    protected $signature = 'chronicle:list
        {--active=true : Select active instances, inactive instances, or all (true, false, all)}
        {--status= : Filter by status (running, suspended, failed, completed)}
        {--key= : Filter by process key}
        {--process= : Filter by process type}';

    protected $description = 'List Chronicle process instances and their latest recorded steps';

    public function handle(): int
    {
        $active = $this->option('active');
        $status = $this->option('status');
        $key = $this->option('key');
        $process = $this->option('process');

        if (! in_array($active, ['true', 'false', 'all'], true)) {
            $this->error('--active must be true, false, or all.');

            return self::INVALID;
        }

        if ($status !== null && ! in_array($status, ['running', 'suspended', 'failed', 'completed'], true)) {
            $this->error('--status must be running, suspended, failed, or completed.');

            return self::INVALID;
        }

        $query = ProcessInstance::query()->with('latestStep');

        if ($active !== 'all') {
            $query->where('active', $active === 'true');
        }

        if ($status !== null) {
            $query->where('status', $status);
        }

        if ($key !== null) {
            $query->where('key', $key);
        }

        if ($process !== null) {
            $query->where('process_type', $process);
        }

        $instances = $query
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get();

        if ($instances->isEmpty()) {
            $this->info('No matching process instances.');

            return self::SUCCESS;
        }

        $this->table(
            ['Instance ID', 'Process', 'Key', 'Status', 'Active', 'Waiting on', 'Latest step', 'Timestamps'],
            $instances->map(fn (ProcessInstance $instance): array => [
                $instance->id,
                $this->displayText($instance->process_type).($instance->process_version === null ? '' : "\nVersion ".$this->displayText($instance->process_version)),
                $this->displayText($instance->key ?? '—'),
                $instance->status,
                $instance->active ? 'Yes' : 'No',
                $this->formatWait($instance),
                $this->formatStep($instance->latestStep),
                'Created '.($instance->created_at?->toDateTimeString() ?? '—')."\n".
                    'Updated '.($instance->updated_at?->toDateTimeString() ?? '—'),
            ]),
        );

        return self::SUCCESS;
    }

    private function formatWait(ProcessInstance $instance): string
    {
        if ($instance->status !== 'suspended') {
            return '—';
        }

        $lines = [];

        if ($instance->suspended_until !== null) {
            $lines[] = 'Until '.$instance->suspended_until->toDateTimeString();
        }

        if ($instance->suspended_for_signals) {
            $lines[] = 'Signals '.$this->displayText(implode(', ', $instance->suspended_for_signals));
        }

        return $lines === [] ? '—' : implode("\n", $lines);
    }

    private function formatStep(?JournalEntry $step): string
    {
        if ($step === null) {
            return '—';
        }

        $lines = [$step->entry_type->value.' #'.$step->sequence, $this->displayText($step->step_key)];

        if ($step->description !== null && $step->description !== '') {
            $lines[] = $this->displayText($step->description);
        }

        $lines[] = $step->recorded_at->toDateTimeString();

        return implode("\n", $lines);
    }

    private function displayText(string $value): string
    {
        return OutputFormatter::escape(preg_replace('/[[:cntrl:]]/', ' ', $value) ?? '');
    }
}
