<?php

declare(strict_types=1);

use Faest\Chronicle\Chronicle;
use Faest\Chronicle\Contracts\Payload;
use Faest\Chronicle\Data\ArrayPayload;
use Faest\Chronicle\Data\CommonScalarPayload;
use Faest\Chronicle\Data\ExceptionPayload;
use Faest\Chronicle\Data\ProcessHandle;
use Faest\Chronicle\Models\JournalEntry;
use Faest\Chronicle\Tests\Fixtures\ExecutorProcess;
use Faest\Chronicle\Tests\Fixtures\LaunchPayload;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * @param  Closure(Payload): mixed  $handler
 * @param  array<string, mixed>|Payload  $payload
 */
function launchExecutorProcess(Closure $handler, Payload|array $payload = []): ProcessHandle
{
    $chronicle = (new Chronicle)
        ->registerProcess(ExecutorProcess::class)
        ->registerPayload(LaunchPayload::class)
        ->registerPayload(CommonScalarPayload::class)
        ->registerPayload(ExceptionPayload::class)
        ->registerPayload(ArrayPayload::class);

    app()->instance(Chronicle::class, $chronicle);
    app()->bind(ExecutorProcess::class, fn (): ExecutorProcess => new ExecutorProcess($handler));

    return $chronicle->launch(ExecutorProcess::class, $payload, 'executor-key');
}

/** @param array<string, mixed> $payload */
function recordExecutorSignal(ProcessHandle $handle, string $name, array $payload = []): JournalEntry
{
    return JournalEntry::query()->create([
        'process_instance_id' => $handle->id(),
        'entry_type' => 'signal',
        'step_key' => $name,
        'sequence' => null,
        'payload_type' => ArrayPayload::type(),
        'payload' => $payload,
    ]);
}

function createExecutorEffectsTable(): void
{
    Schema::create('executor_effects', function (Blueprint $table): void {
        $table->string('name')->primary();
    });
}
