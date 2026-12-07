<?php

declare(strict_types=1);

use Faest\Chronicle\Models\ProcessInstance;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('runs against an in-memory sqlite database', function (): void {
    expect(config('database.default'))->toBe('testing')
        ->and(DB::connection()->getDriverName())->toBe('sqlite')
        ->and(DB::connection()->getDatabaseName())->toBe(':memory:');
});

it('runs the package migrations', function (): void {
    expect(Schema::hasTable('process_instance'))->toBeTrue()
        ->and(Schema::hasTable('process_journal_entry'))->toBeTrue();
});

it('creates the columns for replaying steps and linking signals and resumes', function (): void {
    expect(Schema::getColumnListing('process_journal_entry'))
        ->toContain('id', 'process_instance_id', 'step_key', 'sequence', 'attempt', 'description',
            'entry_type', 'payload', 'payload_type', 'consumed_by', 'recorded_at');
});

it('starts each test from an empty schema', function (): void {
    expect(DB::table('process_instance')->count())->toBe(0)
        ->and(DB::table('process_journal_entry')->count())->toBe(0);
});

it('reads an empty suspended deadline as null and preserves real deadlines', function (): void {
    $instance = new ProcessInstance;

    expect($instance->setRawAttributes(['suspended_until' => ''])->suspended_until)->toBeNull()
        ->and($instance->setRawAttributes(['suspended_until' => '2026-12-04 15:29:21.546'])->suspended_until?->format('Y-m-d H:i:s.v'))
        ->toBe('2026-12-04 15:29:21.546');
});
