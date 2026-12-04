<?php

declare(strict_types=1);

namespace Faest\Chronicle\Console\Commands;

use Faest\Chronicle\Chronicle;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Symfony\Component\Console\Formatter\OutputFormatter;

final class SignalProcessCommand extends Command
{
    protected $signature = 'chronicle:signal
        {name : signal name}
        {--id= : Process instance ID - required unless --process and --key are specified}
        {--payload= : Signal payload as a JSON object or array}
        {--key= : Instance key - required if --id is omitted}
        {--process= : Process type - required if --id is omitted}';

    protected $description = 'Send signal to an existing process instance';

    public function handle(Chronicle $chronicle): int
    {
        $payload = json_decode((string) ($this->option('payload') ?? '[]'), true);

        if (! is_array($payload)) {
            $this->error('--payload must be a valid JSON object or array.');

            return self::INVALID;
        }

        try {
            $handle = $chronicle->signal(
                $this->argument('name'),
                $this->option('id'),
                $this->option('process'),
                $this->option('key'),
                $payload,
            );
        } catch (InvalidArgumentException $exception) {
            $this->error(OutputFormatter::escape($exception->getMessage()));

            return self::INVALID;
        }

        if ($handle === null) {
            $this->error('No active process instance matches that address.');

            return self::FAILURE;
        }

        $this->info('Process instance ID: '.$handle->id());

        return self::SUCCESS;
    }
}
