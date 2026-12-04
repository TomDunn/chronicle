Operational Commands
=====================

This document covers the artisan scripts that Chronicle provides for use by system operators.

## Listing process instances

Use `chronicle:list` to inspect active instances:

```bash
php artisan chronicle:list
php artisan chronicle:list --active=all --status=failed --process=purchase-approval --key=order-19
```

| Option | Behavior |
| --- | --- |
| `--active=true\|false\|all` | Show active instances, inactive instances, or both. Defaults to `true`. |
| `--status=running\|suspended\|failed\|completed` | Filter to one status. Omitting it includes every status, including pending. |
| `--key=string` | Match the exact process key. |
| `--process=processName` | Match the stored process type. |

The table shows the instance ID, process type and version, key, status, active flag, wait conditions, and creation and update times. The latest step is the activity, wait, or signal wait with the highest recorded sequence for that instance.

## Inspecting a process instance

```bash
php artisan chronicle:show --id=INSTANCE_ID
php artisan chronicle:show --process=purchase-approval --key=order-19
```

Look up any instance by ID. A process type and key select the active instance if there is one, or the most recently created inactive instance. The output includes the instance metadata, document, result, and every journal entry in recorded order, including payloads and links between entries.

## Launching a process

```bash
php artisan chronicle:launch purchase-approval
php artisan chronicle:launch purchase-approval --payload='{"request_id":123}' --key=approval-123
```

Pass a registered process type or its fully qualified class name. `--payload` accepts a JSON object or array and defaults to an empty payload. `--key` is optional. If an active instance already uses that type and key, the command prints its ID and preserves its original launch payload.

`Chronicle::launch()` records a new instance as `pending` and dispatches its first execution on Laravel's default queue after the database transaction commits. Run `php artisan queue:work` to process the job on an asynchronous queue connection. With the `sync` connection, the job runs inline when the transaction commits.

## Sending a signal

```bash
php artisan chronicle:signal approval-submitted --id=INSTANCE_ID --payload='{"decision":"approve"}'
php artisan chronicle:signal approval-submitted --process=purchase-approval --key=approval-123
```

Target an active instance with `--id` or by supplying both `--process` and `--key`. The optional `--payload` accepts a JSON object or array. The command records the signal and prints the instance ID. The scheduler dispatches suspended instances waiting for a matching signal.

## Running the scheduler

```bash
php artisan chronicle:schedule
```

The scheduler runs in the foreground, dispatching eligible suspended instances and recovering expired execution claims. Press Ctrl+C to stop it. With an asynchronous queue connection, run `php artisan queue:work` in a separate terminal to process the jobs.

## Resuming a process

```bash
php artisan chronicle:resume --id=INSTANCE_ID
php artisan chronicle:resume --process=purchase-approval --key=approval-123
```

Pass an instance ID or use the process type and key to select an active instance. The command calls `Chronicle::resume()` and prints the instance ID. If the instance has an unresolved failure, the resume is recorded in its journal and the instance becomes eligible for the scheduler to dispatch. Repeating the command has no effect once the failure has been resolved.
