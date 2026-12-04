<?php

declare(strict_types=1);

use Faest\Chronicle\Chronicle as ChronicleService;
use Faest\Chronicle\Data\ProcessHandle;
use Faest\Chronicle\Facades\Chronicle;
use Faest\Chronicle\Models\ProcessInstance;
use Faest\Chronicle\Tests\Fixtures\LaunchableProcess;

it('resolves the same Chronicle singleton through the facade and container', function (): void {
    $service = app(ChronicleService::class);

    expect($service)->toBeInstanceOf(ChronicleService::class)
        ->and(app(ChronicleService::class))->toBe($service)
        ->and(Chronicle::getFacadeRoot())->toBe($service);
});

it('shares process registrations between the Chronicle facade and resolved service', function (): void {
    $service = Chronicle::registerProcess(LaunchableProcess::class);

    expect($service)->toBe(app(ChronicleService::class));

    $handle = app(ChronicleService::class)->launch(LaunchableProcess::class, ['message' => 'hello'], 'facade-key');

    expect($handle)->toBeInstanceOf(ProcessHandle::class)
        ->and($handle->id())->toBe(ProcessInstance::query()->sole()->id)
        ->and($handle->key())->toBe('facade-key');
});
