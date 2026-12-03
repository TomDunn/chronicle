<?php

declare(strict_types=1);

use Chronicle\Process\Chronicle;
use Chronicle\Process\Enums\EntryType;
use Chronicle\Process\Jobs\ExecuteProcess;
use Chronicle\Process\Models\JournalEntry;
use Chronicle\Process\Models\ProcessInstance;
use Chronicle\Process\Tests\Fixtures\LaunchableProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    app(Chronicle::class)->registerProcess(LaunchableProcess::class);
});

it('records a pending launch with the supplied payload and key', function (): void {
    Queue::fake();

    expect(Artisan::call('chronicle:launch', [
        'process' => LaunchableProcess::getProcessType(),
        '--payload' => '{"foo":"bar"}',
        '--key' => '0',
    ]))->toBe(0);

    $instance = ProcessInstance::query()->sole();
    $entry = JournalEntry::query()->sole();

    expect(Artisan::output())->toContain($instance->id)
        ->and($instance->process_type)->toBe(LaunchableProcess::getProcessType())
        ->and($instance->status)->toBe('pending')
        ->and($instance->key)->toBe('0')
        ->and($entry->entry_type)->toBe(EntryType::Launch)
        ->and($entry->process_instance_id)->toBe($instance->id)
        ->and($entry->payload)->toBe(['foo' => 'bar']);

    $this->artisan('chronicle:launch', [
        'process' => LaunchableProcess::getProcessType(),
        '--payload' => '{"foo":"replacement"}',
        '--key' => '0',
    ])->expectsOutputToContain($instance->id)->assertSuccessful();

    expect(ProcessInstance::query()->count())->toBe(1)
        ->and(JournalEntry::query()->sole()->payload)->toBe(['foo' => 'bar']);

    Queue::assertPushed(ExecuteProcess::class, fn (ExecuteProcess $job): bool => $job->instance->id === $instance->id);
    Queue::assertPushed(ExecuteProcess::class, 1);
});

it('accepts a registered class name and defaults to an empty payload and no key', function (): void {
    $this->artisan('chronicle:launch', ['process' => LaunchableProcess::class])
        ->assertSuccessful();

    expect(ProcessInstance::query()->sole()->key)->toBeNull()
        ->and(JournalEntry::query()->sole()->payload)->toBe([]);
});

it('rejects invalid launch inputs before writing to the database', function (array $arguments, string $error): void {
    $this->artisan('chronicle:launch', $arguments + ['process' => LaunchableProcess::getProcessType()])
        ->expectsOutputToContain($error)
        ->assertExitCode(2);

    expect(ProcessInstance::query()->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0);
})->with([
    'unknown process' => [['process' => 'unknown'], 'is not registered'],
    'malformed JSON' => [['--payload' => '{"foo":'], '--payload'],
    'unsupported scalar' => [['--payload' => 'null'], '--payload'],
]);
