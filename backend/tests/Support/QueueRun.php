<?php

namespace Tests\Support;

use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Redis;
use JsonException;

/**
 * Drives the real queue worker, in this one PHP process, over the real Redis queue of a test. Running several jobs
 * through one Worker object is the same reuse a long-lived queue:work process has.
 */
final class QueueRun
{
    private static string $failedFile = '';

    /**
     * Takes and runs the next $times jobs of the Redis queue (the worker object is the same for all of them).
     */
    public static function work(string $queue, int $times = 1): void
    {
        $worker = app('queue.worker');

        for ($i = 0; $i < $times; $i++) {
            $worker->runNextJob('redis', $queue, new WorkerOptions(sleep: 0, maxTries: 3));
        }
    }

    /**
     * The payloads waiting in the queue, decoded, oldest first (they stay in the queue).
     *
     * @return list<array<string, mixed>>
     */
    public static function waiting(string $queue): array
    {
        $payloads = [];

        foreach (Redis::connection()->lrange('queues:'.$queue, 0, -1) as $raw) {
            $payloads[] = self::decode((string) $raw);
        }

        return array_reverse($payloads);
    }

    /**
     * Takes the oldest waiting payload out of the queue so a test can change it and push it back by hand.
     *
     * @return array<string, mixed>
     */
    public static function take(string $queue): array
    {
        return self::decode((string) Redis::connection()->rpop('queues:'.$queue));
    }

    /**
     * Pushes a payload as it is, without the queue hook (what a bug or a hand-made push would do).
     *
     * @param  array<string, mixed>  $payload
     */
    public static function pushRaw(string $queue, array $payload): void
    {
        app('queue')->connection('redis')->pushRaw(json_encode($payload, JSON_THROW_ON_ERROR), $queue);
    }

    /**
     * Uses a file as the store of failed jobs, for this test only.
     */
    public static function failedJobsInFile(): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'nexus-failed-'.bin2hex(random_bytes(6)).'.log';
        self::$failedFile = $path;
        config(['queue.failed' => ['driver' => 'file', 'path' => $path, 'limit' => 100]]);
        app()->forgetInstance('queue.failer');

        // `queue:work` stores a failed job through this event; the Worker alone does not, so do what the command does.
        app('events')->listen(JobFailed::class, function (JobFailed $event) {
            app('queue.failer')->log($event->connectionName, $event->job->getQueue(), $event->job->getRawBody(), $event->exception);
        });

        return $path;
    }

    /**
     * Uses the failed_jobs table as the store of failed jobs, as production does, with the connection given (the
     * application connection, which may only add a row, or the super-admin connection an operator reads with).
     */
    public static function failedJobsInDatabase(string $connection = 'pgsql'): void
    {
        config(['queue.failed' => ['driver' => 'database-uuids', 'database' => $connection, 'table' => 'failed_jobs']]);
        app()->forgetInstance('queue.failer');

        app('events')->listen(JobFailed::class, function (JobFailed $event) {
            // The worker logs on the application connection, whatever an operator reads with.
            $failer = new DatabaseUuidFailedJobProvider(app('db'), 'pgsql', 'failed_jobs');
            $failer->log($event->connectionName, $event->job->getQueue(), $event->job->getRawBody(), $event->exception);
        });
    }

    /**
     * Removes the failed-jobs file of the test.
     */
    public static function cleanUp(): void
    {
        if (self::$failedFile !== '' && is_file(self::$failedFile)) {
            unlink(self::$failedFile);
        }

        self::$failedFile = '';
    }

    /**
     * @return list<object>
     */
    public static function failedJobs(): array
    {
        return app('queue.failer')->all();
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(string $raw): array
    {
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new \RuntimeException('The queue holds something that is not JSON: '.$raw, 0, $e);
        }

        return is_array($decoded) ? $decoded : [];
    }
}
