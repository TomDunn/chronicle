<?php

declare(strict_types=1);

namespace Faest\Chronicle\Console\Commands;

use Faest\Chronicle\Models\JournalEntry;
use Faest\Chronicle\Models\ProcessInstance;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;

final class ShowProcessCommand extends Command
{
    protected $signature = 'chronicle:show
        {--id= : Process instance ID}
        {--process= : Process type to match with --key}
        {--key= : Instance key to match with --process}';

    protected $description = 'Show a Chronicle process instance and its journal';

    public function handle(): int
    {
        $id = $this->option('id');
        $process = $this->option('process');
        $key = $this->option('key');

        if (is_string($id) && $id !== '' && $process === null && $key === null) {
            $instance = ProcessInstance::query()->find($id);
        } elseif ($id === null && is_string($process) && is_string($key)) {
            $instance = ProcessInstance::query()
                ->where('process_type', $process)
                ->where('key', $key)
                ->orderByDesc('active')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->first();
        } else {
            $this->error('Supply --id or both --process and --key.');

            return self::INVALID;
        }

        if ($instance === null) {
            $this->error('No process instance matches that address.');

            return self::FAILURE;
        }

        $this->table(['Field', 'Value'], [
            ['Instance ID', $this->displayText($instance->id)],
            ['Process', $this->displayText($instance->process_type)],
            ['Version', $this->displayText($instance->process_version)],
            ['Key', $this->displayText($instance->key)],
            ['Status', $this->displayText($instance->status)],
            ['Active', $instance->active ? 'Yes' : 'No'],
            ['Suspended until', $this->displayText($instance->suspended_until?->format('Y-m-d H:i:s.v'))],
            ['Signals', $this->displayJson($instance->suspended_for_signals)],
            ['Claim token', $this->displayText($instance->claim_token)],
            ['Claim expires at', $this->displayText($instance->claim_expires_at?->toDateTimeString())],
            ['Created at', $this->displayText($instance->created_at?->toDateTimeString())],
            ['Updated at', $this->displayText($instance->updated_at?->toDateTimeString())],
        ]);
        $this->line('Document: '.$this->displayJson($instance->document));
        $this->line('Result: '.$this->displayJson($instance->result));

        $this->newLine();
        $this->info('Journal');

        $entries = JournalEntry::query()
            ->where('process_instance_id', $instance->id)
            ->orderBy('recorded_at')
            ->orderBy('id')
            ->cursor();

        $hasEntries = false;
        foreach ($entries as $entry) {
            $hasEntries = true;
            $this->showEntry($entry);
        }

        if (! $hasEntries) {
            $this->line('No journal entries.');
        }

        return self::SUCCESS;
    }

    private function showEntry(JournalEntry $entry): void
    {
        $this->line($this->displayText(sprintf('%s  %s  %s', $entry->recorded_at->toDateTimeString(), $entry->entry_type->value, $entry->step_key)));
        $this->line('  ID '.$this->displayText($entry->id));

        foreach ([
            'Sequence' => $entry->sequence,
            'Attempt' => $entry->attempt,
            'Consumed by' => $entry->consumed_by,
            'Description' => $entry->description,
            'Payload type' => $entry->payload_type,
        ] as $label => $value) {
            if ($value !== null) {
                $this->line('  '.$label.' '.$this->displayText((string) $value));
            }
        }

        if ($entry->payload !== null) {
            $this->line('  Payload '.$this->displayJson($entry->payload));
        }

        $this->newLine();
    }

    private function displayJson(mixed $value): string
    {
        if ($value === null) {
            return '—';
        }

        $json = json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);

        return $this->displayText($json === false ? '[unprintable JSON]' : $json);
    }

    private function displayText(?string $value): string
    {
        return OutputFormatter::escape(preg_replace('/[[:cntrl:]]/', ' ', $value ?? '—') ?? '');
    }
}
