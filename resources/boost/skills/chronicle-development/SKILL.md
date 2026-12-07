---
name: chronicle-development
description: >
  Configure and apply the Chronicle package in Laravel applications.
license: MIT
metadata:
  author: tomdunn
---

# Chronicle

Use this skill when a Laravel application needs to integrate the Chronicle package.

## Primary Goal

- apply the `faest/chronicle` package's public API in the smallest correct way

## Workflow

### 1. Inspect the Laravel app context

- confirm the app is a Laravel project
- inspect the target code paths where the package should be applied

### 2. Apply the package's public API

- Implement `Faest\Chronicle\Contracts\Process` with a stable process type and a `run()` method that yields steps when the workflow needs them.
- Import `Faest\Chronicle\Facades\Chronicle` to register and launch process classes. The facade resolves the same singleton as `app(\Faest\Chronicle\Chronicle::class)`, so both share registrations.
- Import `Faest\Chronicle\Steps` to construct activities, deadline waits, and signal waits for process generators.
- Give every step a stable `stepKey`; use the optional `description` for operator-facing text.
- `Steps::activity()` accepts a closure without executing it. `Steps::waitUntil()` captures a `DateTimeInterface` deadline as an immutable value. `Steps::awaitSignal()` accepts one signal name.
- Yield `Steps::awaitSignal()` to receive the deserialized `Payload` or `null`. An optional `deadline:` limits delivery to signals recorded before that instant. Catch `Faest\Chronicle\Exceptions\SignalTimeoutException` inside the generator to handle a missed deadline.
- Date activity results preserve their concrete class, microseconds, and timezone name. Supported classes are `DateTime`, `DateTimeImmutable`, `Carbon\Carbon`, `Carbon\CarbonImmutable`, and `Illuminate\Support\Carbon`; custom subclasses require an explicit `Payload` implementation.
- Older datetime payloads without type metadata keep their previous Carbon decoding behavior; their original class and named timezone cannot be recovered.
- Yield activities from `run()` so Chronicle can save their results and reuse them during replay.
- Send named signals with `Chronicle::signal('approval-submitted', instanceId: $handle->id(), payload: ['decision' => 'approve'])` or supply `process` and `key` together. Payloads can be arrays, `Payload` objects, or values supported by `CommonScalarPayload`. A signal can arrive before the process reaches its wait. The scheduler picks up suspended instances with a matching signal.
- Run `php artisan chronicle:signal approval-submitted --id=INSTANCE_ID --payload='{"decision":"approve"}'` to record a signal and print the instance ID. Use `--process` and `--key` together to address the instance by key. The JSON payload is optional.
- Call `Chronicle::resume($instanceId)` to authorize an operator resume of a failed instance. Use a stable idempotency key for external side effects that may run again during retries or after a resume.
- Run `php artisan chronicle:resume --id=INSTANCE_ID` to authorize a resume from the CLI. Use `--process` and `--key` together to target the active keyed instance. The scheduler dispatches the resumed instance.
- Run `php artisan chronicle:list` to inspect active instances and their latest recorded activity, wait, or signal wait. Use `--active=false` for inactive instances or `--active=all` for both. Combine `--status`, `--key`, and `--process` to narrow the list.
- Run `php artisan chronicle:show --id=INSTANCE_ID` to inspect an instance and its full journal. `--process` and `--key` select the active instance or the newest inactive match.
- Run `php artisan chronicle:launch purchase-approval --payload='{"request_id":123}' --key=approval-123` to launch a registered process and print its instance ID. Both options are optional, and `--payload` accepts a JSON object or array. `Chronicle::launch()` dispatches the first execution on Laravel's default queue after commit. Run `php artisan queue:work` for an asynchronous connection.
- Run `php artisan chronicle:schedule` in the foreground to dispatch eligible suspended instances and recover expired execution claims. Press Ctrl+C to stop it. Use a separate queue worker with an asynchronous connection.
- On Db2 for i, set the target schema on the host app's `db2` connection before running Chronicle's published migrations. Use the same connection for the scheduler and process execution.

## Rules, References, and Templates

Read before executing:

- `src/Steps.php` for factory signatures and `src/Steps/` for the returned step types
- `src/Facades/Chronicle.php` for facade methods and `tests/Feature/ChronicleFacadeTest.php` for shared singleton behavior
- `tests/Feature/ChronicleSignalTest.php` for signal delivery and scheduler behavior
- `tests/Unit/StepsTest.php` for construction behavior and deadline handling
- `docs/activity-retries.md` for activity retry and resume behavior
- `docs/operational-commands.md` for Artisan options and examples

## Examples

```php
use Faest\Chronicle\Steps;

$activity = Steps::activity(
    'prepare-request',
    fn () => ['reference' => 'ref-123'],
    description: 'Prepare the approval request',
);

$wait = Steps::waitUntil('reminder-time', new DateTimeImmutable('2030-01-01T00:00:00Z'));
$signal = Steps::awaitSignal('approval-decision', 'approved');
```

In a consuming application test, assert that `$activity->stepKey` is `prepare-request` and that its callback has not run merely because the step was constructed.

## Anti-patterns

- do not document package internals here; keep the skill focused on adoption in Laravel apps
- do not execute nondeterministic work before passing its closure to `Steps::activity()`
- do not expect these helpers to persist journal entries or execute a process
