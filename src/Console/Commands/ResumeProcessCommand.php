<?php

declare(strict_types=1);

namespace Faest\Chronicle\Console\Commands;

use Faest\Chronicle\Chronicle;
use Faest\Chronicle\Models\ProcessInstance;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;

final class ResumeProcessCommand extends Command
{
    protected $signature = 'chronicle:resume
        {--id= : Process instance ID}
        {--process= : Process type to match with --key}
        {--key= : Active instance key to match with --process}';

    protected $description = 'Resume a failed Chronicle process instance';

    public function handle(Chronicle $chronicle): int
    {
        $id = $this->option('id');
        $process = $this->option('process');
        $key = $this->option('key');

        $byId = is_string($id) && $id !== '' && $process === null && $key === null;
        $byKey = $id === null && is_string($process) && is_string($key);

        if (! $byId && ! $byKey) {
            $this->error('Supply --id or both --process and --key.');

            return self::INVALID;
        }

        try {
            $instanceId = $byId ? $id : ProcessInstance::query()
                ->where('process_type', $process)
                ->where('key', $key)
                ->where('active', true)
                ->firstOrFail(['id'])->id;

            $chronicle->resume($instanceId);
        } catch (ModelNotFoundException) {
            $this->error('No process instance matches that address.');

            return self::FAILURE;
        }

        $this->info('Process instance ID: '.$instanceId);

        return self::SUCCESS;
    }
}
