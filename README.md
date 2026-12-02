<div align="center">
    <h1>Chronicle</h1>
</div>

<p align="center">
    <a href="https://packagist.org/packages/tomdunn/chronicle"><img src="https://img.shields.io/packagist/v/tomdunn/chronicle.svg?style=flat-square" alt="Packagist"></a>
    <a href="https://packagist.org/packages/tomdunn/chronicle"><img src="https://img.shields.io/packagist/php-v/tomdunn/chronicle.svg?style=flat-square" alt="PHP from Packagist"></a>
    <a href="https://packagist.org/packages/tomdunn/chronicle"><img src="https://badge.laravel.cloud/badge/tomdunn/chronicle?style=flat" alt="Laravel versions"></a>
    <a href="https://github.com/tomdunn/chronicle/actions"><img alt="GitHub Workflow Status (main)" src="https://img.shields.io/github/actions/workflow/status/tomdunn/chronicle/tests.yml?branch=main&label=Tests&style=flat-square"></a>
    <a href="https://packagist.org/packages/tomdunn/chronicle"><img src="https://img.shields.io/packagist/dt/tomdunn/chronicle.svg?style=flat-square" alt="Total Downloads"></a>
</p>

Orchestration for business processes

## Installation

You can install the package via Composer:

```bash
composer require tomdunn/chronicle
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

### Publishing the Views

```bash
php artisan vendor:publish --tag="chronicle-views"
```

### Publishing the Public Assets

```bash
php artisan vendor:publish --tag="chronicle-assets"
```

## Usage

Implement `Chronicle\Process\Contracts\Process` and yield activities and waits created with `Chronicle\Process\Steps` from its `run()` method.

Import the Chronicle facade to register and launch a process:

```php
use App\Processes\ApprovalProcess;
use Chronicle\Process\Facades\Chronicle;

Chronicle::registerProcess(ApprovalProcess::class);

$handle = Chronicle::launch(ApprovalProcess::class, ['request_id' => 123], key: 'approval-123');
```

The facade and `app(\Chronicle\Process\Chronicle::class)` share the same singleton and process registry.

Activity date results preserve their concrete type, microseconds, and timezone name during replay.
Supported types are `DateTime`, `DateTimeImmutable`, `Carbon\Carbon`, `Carbon\CarbonImmutable`, and `Illuminate\Support\Carbon`.
Custom date subclasses require an explicit `Payload` implementation. Older datetime records without type metadata retain their previous Carbon decoding behavior.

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
