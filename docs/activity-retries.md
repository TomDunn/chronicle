Activity Error Handling & Retry Design 
========================================

## Overview

Error handling is a first class concern in Chronicle. Chronicle processes can automatically retry and recover from retry-able errors encountered during activity invocations.

Chronicle also provides a way to resume failed processes.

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


## Executor Behavior

### During Execute (non-replay)

Precedence for determining if an exception thrown by the activity callback can be retried:
 - If the exception thrown by the activity implements the HasRetryStatus interface, then ```isRetryable()``` on the exception will be used.
 - Else if ```retryableExceptions``` is populated, check if the thrown exception is an instance of any listed class, including subclasses.
 - Else if ```retryableExceptions``` is not populated but retryByDefault is true, then retry
 - Else, do not retry
 - Note: a non-null, non-empty ```retryableExceptions``` and ```retryByDefault = true``` is not allowed. If detected a non-retryable chronicle exception shall be thrown.

Whenever a process yields an activity step, validate the retry policy:
 - The size of backOffMillis must match maxAttempts - 1. Otherwise throw an InvalidStepException. This way the exception will surface during the processor author's automated tests, even if an exception is not thrown.
 - If the activity has no retry policy, use `maxAttempts = 1`.

An error converting an activity result is a non-retryable activity error. An error recording the result in the journal is a retryable activity error, subject to `maxAttempts`. A retry can rerun the callback, so activities with external side effects should be idempotent.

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
        - Set suspended until as now() + backOffMillis[attempt - 1] + random_in_range(0, jitterMillis)
        - Clear execution claim fields
    - Else:
        - Record a 'activity_failure' journal entry using the same sequence and entry key as the activity.
        - Set process status as 'failed'
        - Clear execution claims.
If the executor encounters a non-retryable activity error, it must:
 - Record an activity_error in the process journal with the error details
 - Record an activity_failure in the process journal to indicate that the process requires a resume in order to continue.
 - Set the process status to failed
 - Set suspended_until and suspended_for_signals to null
 - Set the execution claim fields to null

If the process body throws outside of activity invocation, including during replay, record a `process_failure` entry with the error details and no step sequence. Set the process status to `failed` and clear the suspension and execution claim fields in the same transaction.

### During Replay

- Include `activity_failure` in the replay entries. Exclude `process_failure` and `resume` from step replay.
- Before calling `Process::run()`, if the latest journal entry in append order excluding `signal` and `resume` is a `process_failure`, require a `resume` whose `consumed_by` matches that failure's ID. If none exists, set the status back to `failed`, clear the execution claim fields, and return a failed execution summary. If a matching resume exists, start from the launch payload and replay normally, reusing recorded activity results.
- An journal entry type and step entry type mismatch is ok if the step is an activity and the journal entry type is activity_failure. (ie, don't throw ReplayException)
- If the journal entry type is activity failure and the step entry type is activity, THEN:
    - Check for a resume signal whose consumed_by field matches the current activity_failure entry id.
    - If it doesn't exist, do not try to locate an unconsumed resume signal.
    - If a resume signal is found:
        - Allow the replay loop to continue BUT DO NOT call send or next on the generator
        - This will allow the executor to enter the "execution" path on the next loop iteration.
        - Since we avoided calling send() or next on the generator, the "execution" path will be able
            to invoke the activity again. It will also move to the next sequence number.
    - If no signal is found, then the process cannot continue, the activity retries were exhausted and
        the operator has not indicated that the process can continue. Return ExecutionSummary of Failed and ensure
        the process status is returned to ```failed``` as we as clearing the execution claim fields.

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

The resume method:
 - Starts a transaction
 - Acquires an update lock on the process instance
 - Finds the latest journal entry in append order, excluding `signal` and `resume`.
 - If that entry is an `activity_failure` or `process_failure` with a matching `resume`, returns early as a duplicate before checking the process status.
 - Asserts that the process is `failed` and the selected entry is an `activity_failure` or `process_failure`.
 - Inserts a `resume` journal entry with `consumed_by` set to the selected failure's ID.
 - Sets the process status to `suspended` and clears `suspended_until` and `suspended_for_signals` so the scheduler can pick it up immediately.
 - Commits the transaction

`resume($instanceId)` targets the current failure. A delayed request can resume a newer failure.
