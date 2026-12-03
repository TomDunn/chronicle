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

## Launching a process

```bash
php artisan chronicle:launch purchase-approval
php artisan chronicle:launch purchase-approval --payload='{"request_id":123}' --key=approval-123
```

Pass a registered process type or its fully qualified class name. `--payload` accepts a JSON object or array and defaults to an empty payload. `--key` is optional. If an active instance already uses that type and key, the command prints its ID and preserves its original launch payload.

`Chronicle::launch()` records a new instance as `pending` and dispatches its first execution on Laravel's default queue after the database transaction commits. Run `php artisan queue:work` to process the job on an asynchronous queue connection. With the `sync` connection, the job runs inline when the transaction commits.

## Sending a signal

## Resuming a process
