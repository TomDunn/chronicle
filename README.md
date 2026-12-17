<div align="center">
    <h1>Chronicle</h1>
</div>

<p align="center">
    <a href="https://packagist.org/packages/faest/chronicle"><img src="https://img.shields.io/packagist/v/faest/chronicle.svg?style=flat-square" alt="Packagist"></a>
    <a href="https://packagist.org/packages/faest/chronicle"><img src="https://img.shields.io/packagist/php-v/faest/chronicle.svg?style=flat-square" alt="PHP from Packagist"></a>
    <a href="https://packagist.org/packages/faest/chronicle"><img src="https://badge.laravel.cloud/badge/faest/chronicle?style=flat" alt="Laravel versions"></a>
    <a href="https://github.com/tomdunn/chronicle/actions"><img alt="GitHub Workflow Status (main)" src="https://img.shields.io/github/actions/workflow/status/tomdunn/chronicle/tests.yml?branch=main&label=Tests&style=flat-square"></a>
    <a href="https://packagist.org/packages/faest/chronicle"><img src="https://img.shields.io/packagist/dt/faest/chronicle.svg?style=flat-square" alt="Total Downloads"></a>
</p>

Orchestration for business processes

## Installation

You can install the package via Composer:

```bash
composer require faest/chronicle
```

You may publish all of the package's resources at once:

```bash
php artisan vendor:publish --tag="chronicle"
```

Or, you may publish each resource individually:

### Publishing the Configuration File

```bash
php artisan vendor:publish --tag="chronicle-config"
```

### Publishing and Running the Migrations

```bash
php artisan vendor:publish --tag="chronicle-migrations"
php artisan migrate
```

For Db2 for i, configure the host application's `db2` connection with the target schema and run the migrations on that connection. Chronicle uses the connection's current schema for its tables and indexes.

### Publishing the Views

```bash
php artisan vendor:publish --tag="chronicle-views"
```

### Publishing the Public Assets

```bash
php artisan vendor:publish --tag="chronicle-assets"
```

## Usage

Implement `Faest\Chronicle\Contracts\Process` and yield activities and waits created with `Faest\Chronicle\Steps` from its `run()` method.

Import the Chronicle facade to register and launch a process:

```php
use App\Processes\ApprovalProcess;
use Faest\Chronicle\Facades\Chronicle;

Chronicle::registerProcess(ApprovalProcess::class);

$handle = Chronicle::launch(ApprovalProcess::class, ['request_id' => 123], key: 'approval-123');
```

The facade and `app(\Faest\Chronicle\Chronicle::class)` share the same singleton and process registry.

Activity date results preserve their concrete type, microseconds, and timezone name during replay.
Supported types are `DateTime`, `DateTimeImmutable`, `Carbon\Carbon`, `Carbon\CarbonImmutable`, and `Illuminate\Support\Carbon`.
Custom date subclasses require an explicit `Payload` implementation. Older datetime records without type metadata retain their previous Carbon decoding behavior.

### Sending a signal

Send a named signal to an active instance:

```php
Chronicle::signal('approval-submitted', instanceId: $handle->id(), payload: ['decision' => 'approve']);
```

Use `process: ApprovalProcess::class, key: 'approval-123'` to address the active instance by key. The `process` argument accepts a registered process class or its process type. `signal()` returns the target handle, or `null` if the address matches no active instance.

Signal payloads accept arrays, `Payload` objects, and values supported by `CommonScalarPayload`. Omit the payload or pass `null` to send a signal without one.

The scheduler picks up suspended instances waiting for a matching signal. Signals sent earlier stay available for a later `Steps::awaitSignal()` call.

`Steps::awaitSignal('review', 'approval-submitted', deadline: $deadline)` accepts an optional deadline. The generator receives a `SignalReceived` with the recorded timestamp and the deserialized payload, which is `null` for a signal without a payload. For a timed wait, Chronicle accepts signals recorded before the deadline, even if the scheduler wakes later. If the deadline arrives first, the generator receives a `SignalTimeoutException`.

When an approval signal carries an array, annotate the received signal with its expected shape for static analysis.

```php
use Faest\Chronicle\Data\ArrayPayload;
use Faest\Chronicle\Data\SignalReceived;
use Faest\Chronicle\Steps;

/** @var SignalReceived<ArrayPayload<array{decision: 'approve'|'reject', reason?: string}>> $signal */
$signal = yield Steps::awaitSignal('review', 'approval-submitted');
$decision = $signal->payload->value()['decision'];
```

For a signal sent with a registered payload class, use that class as the type argument, such as `SignalReceived<ApprovalPayload>`. These annotations describe what the process expects to receive at that `yield`.

Use `Chronicle::signalOnceAndProcess()` to record a signal once per instance and name, then try to advance the process inline after commit. The returned `SignalDelivered` reports delivery and execution separately. An identical retry can still advance an eligible instance. See the [API spec](docs/signal-once-and-process.md) for the transaction and retry behavior.

### Listing process instances

Run `php artisan chronicle:list` to see active instances and their latest recorded steps. See the [operator command reference](docs/operational-commands.md#listing-process-instances) for filters and examples.

Run `php artisan chronicle:show --id=INSTANCE_ID` to inspect an instance and its journal. You can also [look it up by process type and key](docs/operational-commands.md#inspecting-a-process-instance).

### Launching from Artisan

```bash
php artisan chronicle:launch purchase-approval --payload='{"request_id":123}' --key=approval-123
```

The command records the launch, dispatches the first execution on Laravel's default queue after the database commits, and prints the instance ID. Both options are optional. See [launching a process](docs/operational-commands.md#launching-a-process).

### Running the scheduler

Run `php artisan chronicle:schedule` in the foreground to dispatch eligible suspended instances and recover expired execution claims. Press Ctrl+C to stop it. See [running the scheduler](docs/operational-commands.md#running-the-scheduler).

Run `php artisan chronicle:resume --id=INSTANCE_ID` to authorize the scheduler to retry an unresolved failure. See [resuming a process](docs/operational-commands.md#resuming-a-process).

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for more information on what has changed recently.

## Contributing

Thank you for considering contributing to Chronicle! Please review our [contributing guide](.github/CONTRIBUTING.md) to get started.

## Security Vulnerabilities

Please review [our security policy](.github/SECURITY.md) on how to report security vulnerabilities.

## Credits

- [tomdunn](https://github.com/tomdunn)
- [All Contributors](../../contributors)

## License

Chronicle is open-sourced software licensed under the [MIT license](LICENSE.md).
