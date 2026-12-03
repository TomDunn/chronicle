<?php

namespace Workbench\App\Providers;

use Chronicle\Process\Chronicle;
use Chronicle\Process\Data\ArrayPayload;
use Illuminate\Support\ServiceProvider;
use Workbench\App\Processes\DemoApprovalProcess;

class WorkbenchServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap services.
     */
    public function boot(Chronicle $chronicle): void
    {
        $chronicle->registerPayload(ArrayPayload::class)
            ->registerProcess(DemoApprovalProcess::class);
    }
}
