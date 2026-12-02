<?php

declare(strict_types=1);

it('merges the package config', function () {
    expect(config('chronicle.placeholder'))->toBe('default');
});

it('loads the package views', function () {
    expect(view()->exists('chronicle::placeholder'))->toBeTrue();
});

it('registers the artisan command', function () {
    $this->artisan('chronicle:placeholder')
        ->expectsOutputToContain('Process placeholder command executed.')
        ->assertSuccessful();
});
