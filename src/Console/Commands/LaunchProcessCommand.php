<?php

declare(strict_types=1);

namespace Chronicle\Process\Console\Commands;

use Chronicle\Process\Chronicle;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Symfony\Component\Console\Formatter\OutputFormatter;

final class LaunchProcessCommand extends Command
{
    protected $signature = 'chronicle:launch
        {process : Registered process type or class}
        {--payload= : Launch payload as a JSON object or array}
        {--key= : Process instance key}';

    protected $description = 'Launch a registered Chronicle process and dispatch its first execution';

    public function handle(Chronicle $chronicle): int
    {
        $payload = json_decode((string) ($this->option('payload') ?? '[]'), true);

        if (! is_array($payload)) {
            $this->error('--payload must be a valid JSON object or array.');

            return self::INVALID;
        }

        $key = $this->option('key');

        try {
            $handle = $chronicle->launch((string) $this->argument('process'), $payload, is_string($key) ? $key : null);
        } catch (InvalidArgumentException $exception) {
            $this->error(OutputFormatter::escape($exception->getMessage()));

            return self::INVALID;
        }

        $this->info('Process instance ID: '.$handle->id());

        return self::SUCCESS;
    }
}
