<?php

declare(strict_types=1);

use Faest\Chronicle\Enums\EntryType;
use Faest\Chronicle\Models\JournalEntry;
use Faest\Chronicle\Models\ProcessInstance;
use Illuminate\Support\Facades\Artisan;

/** @param array<string, mixed> $attributes */
function showableProcess(array $attributes = []): ProcessInstance
{
    return ProcessInstance::query()->create(array_replace([
        'process_type' => 'purchase-approval',
        'key' => 'order-19',
        'status' => 'suspended',
        'active' => true,
        'document' => [],
    ], $attributes));
}

it('shows instance metadata and the complete journal in recorded order', function (): void {
    $instance = showableProcess([
        'process_version' => '2026-12',
        'document' => ['request' => 19],
        'suspended_for_signals' => ['approved'],
    ]);
    $other = showableProcess(['key' => 'other-key']);

    $wait = JournalEntry::query()->create([
        'process_instance_id' => $instance->id,
        'entry_type' => EntryType::SignalWait,
        'step_key' => 'await-review',
        'sequence' => 2,
        'recorded_at' => '2026-12-04 12:02:00',
    ]);

    foreach ([
        ['entry_type' => EntryType::Launch, 'step_key' => 'initial_launch', 'sequence' => 0, 'recorded_at' => '2026-12-04 12:00:00'],
        ['entry_type' => EntryType::ActivityError, 'step_key' => 'prepare-order', 'sequence' => 1, 'attempt' => 1, 'recorded_at' => '2026-12-04 12:01:00'],
        ['entry_type' => EntryType::Signal, 'step_key' => 'approved', 'description' => '<info>Review submitted</info>', 'recorded_at' => '2026-12-04 12:03:00', 'consumed_by' => $wait->id, 'payload_type' => 'approval', 'payload' => ['decision' => 'approve']],
    ] as $entry) {
        JournalEntry::query()->create($entry + ['process_instance_id' => $instance->id]);
    }

    JournalEntry::query()->create([
        'process_instance_id' => $other->id,
        'entry_type' => EntryType::Launch,
        'step_key' => 'unrelated-launch',
    ]);

    expect(Artisan::call('chronicle:show', ['--id' => $instance->id]))->toBe(0);
    $output = Artisan::output();

    expect($output)
        ->toContain($instance->id, 'purchase-approval', '2026-12', 'order-19', 'suspended', '"request":19', 'Signals', 'approved')
        ->toContain('initial_launch', 'Sequence 0', 'activity_error', 'prepare-order', 'Attempt 1', 'signal_wait', 'await-review')
        ->toContain('2026-12-04 12:03:00', '<info>Review submitted</info>', $wait->id, '"decision":"approve"')
        ->not->toContain($other->id, 'unrelated-launch');

    expect(strpos($output, 'initial_launch'))->toBeLessThan(strpos($output, 'prepare-order'))
        ->and(strpos($output, 'prepare-order'))->toBeLessThan(strpos($output, 'await-review'))
        ->and(strpos($output, 'await-review'))->toBeLessThan(strpos($output, 'Review submitted'));
});

it('prefers the active keyed instance and falls back to the most recent inactive instance', function (): void {
    $active = showableProcess(['created_at' => '2026-12-02 12:00:00']);
    $completed = showableProcess(['active' => false, 'status' => 'completed', 'created_at' => '2026-12-04 12:00:00']);
    $older = showableProcess(['active' => false, 'status' => 'completed', 'created_at' => '2026-12-03 12:00:00']);
    $address = ['--process' => 'purchase-approval', '--key' => 'order-19'];

    $this->artisan('chronicle:show', $address)
        ->expectsOutputToContain($active->id)
        ->doesntExpectOutputToContain($completed->id)
        ->expectsOutput('No journal entries.')
        ->assertSuccessful();

    $active->update(['active' => false, 'status' => 'completed']);

    $this->artisan('chronicle:show', $address)
        ->expectsOutputToContain($completed->id)
        ->doesntExpectOutputToContain($older->id)
        ->assertSuccessful();

    $this->artisan('chronicle:show', ['--id' => $older->id])
        ->expectsOutputToContain($older->id)
        ->assertSuccessful();
});

it('rejects incomplete or conflicting addresses', function (array $options): void {
    $this->artisan('chronicle:show', $options)
        ->expectsOutputToContain('Supply --id or both --process and --key.')
        ->assertExitCode(2);
})->with([
    'no address' => [[]],
    'partial key address' => [['--process' => 'purchase-approval']],
    'both addresses' => [['--id' => 'instance-id', '--process' => 'purchase-approval', '--key' => 'order-19']],
]);

it('reports when the requested instance does not exist', function (): void {
    $this->artisan('chronicle:show', ['--id' => 'missing'])
        ->expectsOutput('No process instance matches that address.')
        ->assertFailed();
});
