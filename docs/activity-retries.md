Activity Error Handling & Retry Design 
========================================

## Overview

Error handling is a first class concern in Chronicle. Chronicle processes can automatically retry and recover from retry-able errors encountered during activity invocations.

Chronicle also provides a way to resume failed processes.

### Notes
 - At this time, sub-second scheduling is not a primary goal for Chronicle. ```suspended_until``` timestamp supports milliseconds. The scheduler does not run on sub-second intervals though.

## Process API

```php
final class SomeProcess implements Process
{

    public function run(Payload $launchPayload, Steps $steps): mixed
    {
        $result = yield $steps->activity(
            'some-activity',
            function () {
                // You can have your activity categorize its own exceptions by throwing
                // exceptions that implement the HasRetryStatus contract.

                // Alternatively you can use the retryableExceptions list to enumerate
                // which exceptions can be retried.
            },
        )->retryPolicy(
            maxAttempts: 4, // 1 initial attempt + 3 retries.
            // the number of millis after a failed attempt before the next attempt 
            backOffMillis: [1000, 5000, 25_000] ,
            retryableExceptions: [SomeException::class],
            retryByDefault: false, // if an exception is not identified as retriable or non-retriable - should we retry it?
            jitterMillis: 500, // the max jitter to apply to a retry. chosen randomly such that 0 <= ACTUAL JITTER <= MAX_JITTER
        );

        return 'DONE';
    }
}
```

## Attempts and the Process Journal

How are retries recorded into the journal? We will add a nullable ```attempt``` column to the journal entry table.

The following is an example of what the entry table could look like. The explanation column below is not a column in the process journal entry table.

| Entry Type      | Step Key | Sequence | Attempt| Explanation |
| --------------- | -------- | -------- | ------ | ----------- |
| launch          |launch    | 0        | - | records the launch payload, no change |
| activity_error  |a1        | 1 | 1 | first attempt resulted in an error |
| activity_error  |a1        | 1 | 2 | 2nd attempt resulted in an error |
| activity        |a1        | 1 | 3 | 3rd attempt succeeded |
| wait            |          | 2 | - | process continued as normal from then on. in this case it enters a wait. |
| activity_error  |a2        | 3 | 1 | Another activity, this one fails too |
| activity_error  |a2        | 3 | 2 | And again.... |
| activity_error  |a2        | 3 | 3 | And again... |
| activity_failure|a2        | 3 | - | That was the last retry, log activty failure in the journal |
| resume          |          | - | - | Operator sends the resume signal. |
| activity        |a2        | 4 | 1 | We start a new attempt sequence for a2 and it succeeds |

Here is an example for ```process_failure```:

| Entry Type      | Step Key | Sequence | Attempt| Explanation |
| --------------- | -------- | -------- | ------ | ----------- |
| launch          |launch    | 0        | - | records the launch payload, no change |
| activity        |a1        | 1 | 1 | an activity succeeds|
| process_failure |a1        | 1 | - | Something failed in the process code between activity calls. We associate process failure with the last successful step - what happened right before this process failure? |
| resume          |          | - | - | Operator sends the resume signal. |
| activity        |a2        | 2 | 1 | We start a new attempt sequence for a2 and it succeeds |


## Executor Behavior

### During Execute (non-replay)

Precedence for determining if an exception thrown by the activity callback can be retried:
 - If the exception thrown by the activity implements the HasRetryStatus interface, then ```isRetryable()``` on the exception will be used.
 - Else if ```retryableExceptions``` is populated, check if the thrown exception is an instance of any listed class, including subclasses.
 - Else if ```retryableExceptions``` is not populated but retryByDefault is true, then retry
 - Else, do not retry
 - Note: a non-null, non-empty ```retryableExceptions``` and ```retryByDefault = true``` is not allowed. If detected a non-retryable chronicle exception shall be thrown.

Whenever a process yields an activity step, validate the retry policy:
 - `backOffMillis` must be a zero-indexed list of non-negative integers.
 - Has a non-negative integer for jitterMillis.
 - The size of backOffMillis must match maxAttempts - 1. Otherwise throw an InvalidStepException. This way the exception will surface during the processor author's automated tests, even if an exception is not thrown.
 - If the activity has no retry policy, use `maxAttempts = 1`.

Run the activity callback, result conversion and serialization, and success journal insert in one database savepoint. If any of these operations fails, roll back the savepoint before recording `activity_error` and updating the process state. This rolls back activity writes made on Chronicle's database connection.

An error converting an activity result is a non-retryable activity error. An error recording the result in the journal is a retryable activity error, subject to `maxAttempts`. Automatic retries and operator resumes can invoke the callback again. For external side effects, use an idempotency key tied to the operation and reuse it across attempts and resumes, including when the journal sequence changes.

If the executor encounters a retryable activity error, it must:
 - Locate the largest attempt number in the process journal where:
   - entry_type is activity_error
   - sequence matches the current activity's
   - step_key matches the current activity's
 - That number represents how many prior attempts have been made.
 - Record a new activity_error entry in the process journal with attempt as prior attempts + 1.
 - If:
    - Attempt  < max attempts as defined by the activity's policy, THEN:
        - Set process status as suspended
        - Calculate the earliest eligible dispatch time as now() + backOffMillis[attempt -1] + random_in_range(0, jitterMillis).
        - If the retry earliest eligible dispatch time is a whole second, leave it as is, otherwise round up to the next second.
        - Set suspended until to the earliest eligible dispatch time. The scheduler will dispatch the process on or after this time.
        - Set suspended_for_signals to null
        - Clear execution claim fields
    - Else:
        - Record a 'activity_failure' journal entry using the same sequence and entry key as the activity.
        - Set process status as 'failed'
        - Clear execution claims.
If the executor encounters a non-retryable activity error, it must:
 - Record an `activity_error` in the process journal with the error details.
 - Record an `activity_failure` with the step key and sequence of the attempted activity. The process requires a resume to continue.
 - Set the process status to failed
 - Set suspended_until and suspended_for_signals to null
 - Set the execution claim fields to null

If the process body throws outside of activity invocation, including during replay, record a `process_failure` with the error details and the step key and sequence of the journal entry the executor was advancing from. Use the launch entry for failures before the first yield. Set the process status to `failed` and clear the suspension and execution claim fields in the same transaction.

### During Replay

The ordered replay entries are `launch`, `activity`, `wait`, `signal_wait`, and `activity_failure`. Check `process_failure` entries through a separate inbox.

Check the `process_failure` inbox before calling `run()` at launch and before calling `send()` for an activity, wait, or signal wait. A `process_failure` matches when its step key and sequence equal those of the entry being replayed. If any matching failure has no `resume` entry whose `consumed_by` equals that failure's ID, set the instance status to `failed`, clear its execution claims, and return an execution summary with outcome `Failed`. Otherwise, continue normal replay.

When the next replay entry is `activity_failure`, verify that the process yielded an activity with the matching step key and that the failure is at the expected sequence. Throw a `ReplayException` if either check fails.

 - If a `resume` entry references the failure's ID in `consumed_by`, advance the journal cursor and sequence past the failure, leaving the generator on the same activity. Continue replay if another entry is available. At the end of step replay, execute the activity at the next sequence and count attempts from that sequence's `activity_error` entries.
 - Otherwise, set the instance status to `failed`, clear its execution claims, and return an execution summary with outcome `Failed`.

### Scheduler Behavior

Because the executor takes care to set suspended_until for retryable exceptions, the current scheduler logic will
automatically pick up processes when they are eligible for retry.

## Resuming

It's common for dependency outages to occur. These outages may span longer than a process is willing to retry for causing it to enter
the ```failed``` state. We can't simply set the process back to suspended or pending, once the executor picks it back up it is going to replay and conclude that the attempts are exhausted and fail the process again.

Thus, we need to record the system/operator's intent to resume the process in the process journal. This way the executor can give the activity a fresh set of attempts. Resume is intended to allow a process to resume from a process_failure
or an activity_failure.

We introduce a new entry_type ```resume```. Resumes functions like a signal.

```php
final class Chronicle
{
    // ...

    public function resume(string $instanceId);
}
```

A process instance can have at most one failure without a linked `resume` entry.

The resume method:
 - Starts a transaction
 - Acquires an update lock on the process instance
 - Finds an ```activity_failure``` or ```process_failure``` entry with no associated resume entry (a resume entry whose consumed_by points to the failure).
 - If no such entry exists, return early - there is nothing to resume.
 - Asserts that the process is `failed` and the selected entry is an `activity_failure` or `process_failure`.
 - Inserts a `resume` journal entry with `consumed_by` set to the selected failure's ID.
 - Sets the process status to `suspended` and clears `suspended_until` and `suspended_for_signals` so the scheduler can pick it up immediately.
 - Commits the transaction

`resume($instanceId)` targets the current failure. A delayed request can resume a newer failure.
