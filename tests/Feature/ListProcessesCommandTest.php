<?php

declare(strict_types=1);

use Chronicle\Process\Enums\EntryType;
use Chronicle\Process\Models\JournalEntry;
use Chronicle\Process\Models\ProcessInstance;
use Illuminate\Support\Facades\Artisan;

/** @param array<string, mixed> $attributes */
function listableProcess(array $attributes = []): ProcessInstance
{
    return ProcessInstance::query()->create(array_replace([
        'process_type' => 'purchase-approval',
        'active' => true,
        'status' => 'pending',
        'document' => [],
    ], $attributes));
}

it('lists active instances by default and can include or select inactive instances', function (): void {
    $active = listableProcess();
    $inactive = listableProcess(['active' => false, 'status' => 'completed']);

    $this->artisan('chronicle:list')
        ->expectsOutputToContain($active->id)
        ->doesntExpectOutputToContain($inactive->id)
        ->assertSuccessful();

    $this->artisan('chronicle:list', ['--active' => 'false'])
        ->expectsOutputToContain($inactive->id)
        ->doesntExpectOutputToContain($active->id)
        ->assertSuccessful();

    $this->artisan('chronicle:list', ['--active' => 'all'])
        ->expectsOutputToContain($active->id)
        ->expectsOutputToContain($inactive->id)
        ->assertSuccessful();
});

it('combines status, key, and process type filters', function (string $status): void {
    $target = listableProcess(['key' => 'order-19', 'status' => $status, 'active' => false]);
    $wrongStatus = listableProcess(['key' => 'order-19', 'status' => 'pending', 'active' => false]);
    $wrongKey = listableProcess(['key' => 'order-190', 'status' => $status, 'active' => false]);
    $wrongType = listableProcess(['key' => 'order-19', 'process_type' => 'purchase-approval-v2', 'status' => $status, 'active' => false]);

    $this->artisan('chronicle:list', [
        '--active' => 'all',
        '--status' => $status,
        '--key' => 'order-19',
        '--process' => 'purchase-approval',
    ])
        ->expectsOutputToContain($target->id)
        ->doesntExpectOutputToContain($wrongStatus->id)
        ->doesntExpectOutputToContain($wrongKey->id)
        ->doesntExpectOutputToContain($wrongType->id)
        ->assertSuccessful();
})->with(['running', 'suspended', 'failed', 'completed']);

it('prints instance metadata and the latest activity or wait by journal sequence', function (EntryType $type): void {
    $instance = listableProcess([
        'process_version' => '2026-12',
        'key' => 'order-19',
        'status' => 'suspended',
        'suspended_until' => '2026-12-03 12:00:00',
        'suspended_for_signals' => ['approval-submitted'],
    ]);

    foreach ([
        [EntryType::Activity, 'earlier-step', 1, '2026-12-03 11:01:00'],
        [$type, 'review-purchase', 2, '2026-12-03 11:00:00'],
        [EntryType::ActivityError, 'ignored-error', 3, '2026-12-03 11:02:00'],
        [EntryType::Signal, 'ignored-signal', null, '2026-12-03 11:03:00'],
    ] as [$entryType, $key, $sequence, $recordedAt]) {
        JournalEntry::query()->create([
            'process_instance_id' => $instance->id,
            'entry_type' => $entryType,
            'step_key' => $key,
            'sequence' => $sequence,
            'recorded_at' => $recordedAt,
            'description' => 'Review a purchase request',
        ]);
    }

    expect(Artisan::call('chronicle:list'))->toBe(0);
    expect(Artisan::output())
        ->toContain($instance->id, 'purchase-approval', 'Version 2026-12', 'order-19', 'suspended')
        ->toContain('2026-12-03 12:00:00', 'approval-submitted')
        ->toContain($type->value.' #2', 'review-purchase', 'Review a purchase request', '2026-12-03 11:00:00')
        ->not->toContain('earlier-step', 'ignored-error', 'ignored-signal');
})->with([EntryType::Activity, EntryType::Wait, EntryType::SignalWait]);

it('reports an empty result successfully', function (): void {
    $this->artisan('chronicle:list')
        ->expectsOutput('No matching process instances.')
        ->assertSuccessful();
});

it('rejects invalid filter values', function (string $option, string $value): void {
    $this->artisan('chronicle:list', [$option => $value])
        ->expectsOutputToContain($option)
        ->assertExitCode(2);
})->with([
    'invalid activity' => ['--active', 'yes'],
    'invalid status' => ['--status', 'unknown'],
]);
