Signal Once and Process
=======================

## Overview

`signalOnceAndProcess()` records one signal per process instance and signal name, then attempts to advance that instance in the caller's PHP process. The signal is durable before processing starts. The caller can tell whether Chronicle recorded a new signal and how far the inline execution got.

## API

The Chronicle service and facade expose this method with the same arguments as `signalOnce()`.

```php
public function signalOnceAndProcess(
    string $signalName,
    ?string $instanceId = null,
    ?string $process = null,
    ?string $key = null,
    mixed $payload = null,
): SignalDelivered;
```

`SignalDelivered` gains a nullable `executionSummary` property of type `?ExecutionSummary`. Its `signalDeliveryOutcome` reports `Delivered` for a new entry and `PreviouslyDelivered` for an existing entry. The summary reports the result of the inline execution. `Skipped` means Chronicle found no eligible work it could claim on that instance. A `null` summary means the attempt is deferred until the caller's transaction commits.

## Recording the signal

1. Validate the signal name and require either an instance ID or both a process type and a key. A registered process class is accepted in place of its type.
2. Lock the targeted process instance in the same transaction as the journal lookup and insert. A process type and key select the active instance. An instance ID also allows a retry to find a previously recorded signal after the instance becomes inactive.
3. Find the first `signal` entry for that instance and name, ordered by `recorded_at` and then `id`. This includes entries written through `signal()` and entries already linked to a wait. An identical retry returns `PreviouslyDelivered` and preserves the original payload, timestamp, and wait link.
4. Compare retries using the normalized payload type and JSON value. JSON object key order is irrelevant, and array element order matters. A different payload for an existing signal raises `Faest\Chronicle\Exceptions\SignalConflictException` before processing starts.
5. If an active instance has no matching entry, append a normal `signal` entry and return `Delivered` for the recording phase. A missing instance or an inactive instance without a matching entry raises `ModelNotFoundException`.

## Processing after commit

Once the signal transaction commits, try one execution pass on the addressed instance. If the caller opened a transaction on Chronicle's connection, defer the attempt until the outermost commit. Rolling back the caller's transaction discards the new entry and the deferred attempt.

| Instance state | Inline behavior |
| --- | --- |
| `pending` and unclaimed | Try to claim the instance for execution. |
| `suspended` and unclaimed | Try to claim it if the scheduler would consider it ready. |
| Claimed, inactive, failed, or waiting for another condition | Skip inline execution. The existing scheduler and operator-resume behavior applies. |

Use Chronicle's existing claim token and expiry. The scheduler, worker, and inline caller must compete for the same claim. Claim an eligible suspended instance atomically so an interruption leaves it either eligible for the scheduler or recoverable through an expired claim. A pending instance can still be picked up by its queued job if the inline caller has yet to claim it. A duplicate signal can also trigger an inline attempt if the instance is eligible.

The executor continues through replay until it completes, suspends, schedules a retry, or fails. Signal matching, deadlines, `SignalReceived` payloads, and consumption links follow the existing executor rules. The signal remains committed if inline execution fails. `processHandle` reflects the instance state observed when the call returns.

## Approval Workflow Example

```php
$delivery = Chronicle::signalOnceAndProcess(
    'reviewer-decision',
    instanceId: $instanceId,
    payload: [
        'outcome' => 'APPROVED',
        'decided_by_id' => $actorId,
        'reason' => $reason,
    ],
);
```

The client application authorizes the submission and validates the decision. The signal records who decided and what they selected. The process applies the decision in a Chronicle activity. The caller can check `executionSummary` to see how far the inline attempt progressed.

## Acceptance cases

- A first signal wakes a matching wait and returns `Delivered` with the execution summary.
- An identical retry preserves the original entry, even after consumption or completion. If the first inline attempt was missed, the retry can advance the instance.
- A conflicting retry raises `SignalConflictException` before execution and preserves the accepted decision.
- A signal sent before the process reaches its wait stays available for replay.
- A scheduler and inline caller racing for the same instance produce one execution claim. An interruption after signal commit leaves the instance available to the scheduler or claim recovery.
- An enclosing transaction defers inline execution until commit. A rollback discards the new signal and leaves the executor uncalled.
