<?php

namespace App\Services\Database;

use App\Console\Commands\DatabaseDumpCommand;
use App\Exceptions\ExceptionFactory;
use App\Exceptions\FatalExceptionFactory;
use App\Services\Database\Jobs\AbstractDatabaseJob;
use App\Services\Database\Jobs\DatabaseCommandJob;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Throwable;

/**
 * The queue of the dumps and restores asked for in the app, and of the nightly dump. A dump takes too long for
 * a request of the web server, so the queue is worked from the command line, by DatabaseQueueWorkCommand, which the
 * scheduler starts (see routes/console.php). Where no cron runs the scheduler, e.g. in the dev container, nothing
 * queued runs until that command is run by hand.
 *
 * The queue is a SQLite database next to the one of the dumps, not a table of the main database, as a restore
 * replaces the whole main database: it would bring back the jobs that were queued when the dump was made,
 * and drop the job of the restore itself.
 *
 * With APP_DB_QUEUE_SYNC there is no queue: a job asked for in the app runs right after the response, in the process
 * of the web server, and the nightly dump runs right away. It is for a server whose dumps are small and wanted at
 * once, e.g. the one of the integration tests, which dump and restore many times and cannot wait for the scheduler.
 */
final class DatabaseQueue
{
    public const string QUEUE_CONNECTION = 'database';
    private const string DB_CONNECTION = 'queue';

    public static function isSync(): bool
    {
        return Config::boolean('app.db.queue_sync');
    }

    /**
     * Called before the row of a dump or restore is saved. With APP_DB_QUEUE_SYNC, the job runs after the response,
     * when a busy database can no longer be told, so it is told now. Through the queue, the job waits instead.
     */
    public static function checkNotBusy(): void
    {
        if (self::isSync() && DatabaseOperationLock::isHeldElsewhere()) {
            ExceptionFactory::dbBusy()->throw();
        }
    }

    /** @throws Throwable when the job cannot be queued, and then a dump or restore is marked as failed */
    public static function push(object $job): void
    {
        if (self::isSync()) {
            // On the command line, e.g. in the tests, there is no response to wait for.
            if (App::runningInConsole()) {
                self::runNow($job);
            } else {
                App::terminating(fn() => self::runNow($job));
            }
            return;
        }
        try {
            self::createDatabase();
            Queue::connection(self::QUEUE_CONNECTION)->push($job);
        } catch (Throwable $exception) {
            // Its row is saved as creating or restoring by now, and with no job in the queue, nothing would end it.
            if ($job instanceof AbstractDatabaseJob) {
                $job->failed($exception);
            }
            throw $exception;
        }
    }

    /**
     * Runs the job as the worker would, holding the lock of the operations. A job that fails marks its row itself,
     * and is reported, as nobody waits for it, just like for a job of the queue.
     */
    private static function runNow(object $job): void
    {
        try {
            DatabaseOperationLock::hold(
                fn() => Bus::dispatchSync($job),
                whenBusy: function () use ($job): void {
                    // Taken in between, as it was free when the job was asked for (see checkNotBusy()).
                    Log::warning('The lock of the operations is taken, so ' . $job::class . ' did not run');
                    if ($job instanceof AbstractDatabaseJob) {
                        $job->failed(ExceptionFactory::dbBusy());
                    }
                },
            );
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * The nightly dump, which the scheduler runs (see routes/console.php), through the queue, so that it waits for
     * what was asked for before it. It is the backup of the database, so when the queue cannot take it, it is made
     * right away, as it is without a queue.
     */
    public static function pushNightlyDump(): void
    {
        $parameters = ['mode' => 'auto'];
        if (!self::isSync()) {
            try {
                self::push(new DatabaseCommandJob(DatabaseDumpCommand::NAME, $parameters));
                return;
            } catch (Throwable $exception) {
                report($exception);
            }
        }
        $code = Artisan::call(DatabaseDumpCommand::NAME, $parameters);
        if ($code !== 0) {
            throw new RuntimeException("The nightly dump ended with code $code: " . trim(Artisan::output()));
        }
    }

    /**
     * Whether a worker has anything to do: a job waiting, or one whose worker got killed, to fail it. False while
     * a worker runs, or a command holds the lock of the operations, as no worker can start then, so that none starts
     * every minute for nothing. False also where nothing was ever queued.
     *
     * It never throws: the scheduler asks it outside the error handling of its tasks, so an exception would end its
     * whole run, together with the nightly dump. It is reported, and the queue waits until it is fixed.
     */
    public static function hasJobs(): bool
    {
        try {
            $path = self::path();
            if ($path === null || !file_exists($path) || DatabaseOperationLock::isHeldElsewhere()) {
                return false;
            }
            return DB::connection(self::DB_CONNECTION)->table('jobs')
                ->where(fn(Builder $query) => $query->whereNotNull('reserved_at')->orWhere('available_at', '<=', time()))
                ->exists();
        } catch (Throwable $exception) {
            report($exception);
            return false;
        }
    }

    /**
     * Called by the worker holding the lock of the operations, when no other worker can run, so that a job still
     * taken was left by one that got killed. Its taking is made expired, so that the worker takes it at once, and as
     * it has had its one attempt, fails it (see AbstractDatabaseJob::failed()), rather than after retry_after.
     */
    public static function expireReservations(): void
    {
        self::createDatabase();
        DB::connection(self::DB_CONNECTION)->table('jobs')->whereNotNull('reserved_at')->update(['reserved_at' => 0]);
    }

    /**
     * The ids of the dumps of the jobs in the queue, waiting or running. They are found in the payloads, which hold
     * the jobs serialized, with the dump as its id (see SerializesModels), so any other uuid comes with them.
     *
     * @return list<string>
     */
    public static function queuedDbDumpIds(): array
    {
        $path = self::path();
        if ($path === null || !file_exists($path)) {
            return [];
        }
        $ids = [];
        foreach (DB::connection(self::DB_CONNECTION)->table('jobs')->pluck('payload') as $payload) {
            preg_match_all('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/', $payload, $matches);
            array_push($ids, ...$matches[0]);
        }
        return array_values(array_unique($ids));
    }

    private static function path(): ?string
    {
        return Config::get('database.connections.' . self::DB_CONNECTION . '.database');
    }

    /** The database file and the tables of Laravel's database queue, created on the first push. */
    private static function createDatabase(): void
    {
        $path = self::path() ?? FatalExceptionFactory::unexpected()->throw();
        if (!file_exists($path)) {
            // Readable by the owner only, like the database of the dumps, from the moment it is created.
            $umask = umask(0077);
            try {
                touch($path);
            } finally {
                umask($umask);
            }
        }
        // "If not exists", as two requests may come to it at once. The tables are the ones of Laravel's migrations.
        $connection = DB::connection(self::DB_CONNECTION);
        $connection->statement(
            'create table if not exists "jobs" ("id" integer primary key autoincrement not null,'
            . ' "queue" varchar not null, "payload" text not null, "attempts" integer not null,'
            . ' "reserved_at" integer, "available_at" integer not null, "created_at" integer not null)',
        );
        $connection->statement('create index if not exists "jobs_queue_index" on "jobs" ("queue")');
        $connection->statement(
            'create table if not exists "failed_jobs" ("id" integer primary key autoincrement not null,'
            . ' "uuid" varchar not null, "connection" text not null, "queue" text not null,'
            . ' "payload" text not null, "exception" text not null,'
            . ' "failed_at" datetime not null default CURRENT_TIMESTAMP)',
        );
        $connection->statement(
            'create unique index if not exists "failed_jobs_uuid_unique" on "failed_jobs" ("uuid")',
        );
    }
}
