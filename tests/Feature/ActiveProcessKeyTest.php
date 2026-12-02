<?php

declare(strict_types=1);

use Chronicle\Process\Models\ProcessInstance;
use Illuminate\Database\UniqueConstraintViolationException;

it('allows inactive rows to share a key with an active row', function (): void {
    $instance = [
        'process_type' => 'example',
        'key' => 'shared-key',
        'active' => false,
        'status' => 'completed',
        'document' => [],
    ];

    ProcessInstance::query()->create($instance);
    ProcessInstance::query()->create($instance);
    ProcessInstance::query()->create(array_replace($instance, ['active' => true, 'status' => 'pending']));

    expect(ProcessInstance::query()->count())->toBe(3);
});

it('rejects a second active row with the same key', function (): void {
    $instance = [
        'process_type' => 'example',
        'key' => 'shared-key',
        'active' => true,
        'status' => 'pending',
        'document' => [],
    ];

    ProcessInstance::query()->create($instance);

    expect(fn () => ProcessInstance::query()->create($instance))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('allows a key to be reused after its active row becomes inactive', function (): void {
    $instance = [
        'process_type' => 'example',
        'key' => 'shared-key',
        'active' => true,
        'status' => 'pending',
        'document' => [],
    ];

    $first = ProcessInstance::query()->create($instance);
    $first->update(['active' => false, 'status' => 'completed']);
    ProcessInstance::query()->create($instance);

    expect(ProcessInstance::query()->where('active', true)->count())->toBe(1)
        ->and(ProcessInstance::query()->count())->toBe(2);
});
