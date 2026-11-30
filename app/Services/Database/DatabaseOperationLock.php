<?php

namespace App\Services\Database;

use App\Exceptions\ExceptionFactory;
use App\Exceptions\FatalExceptionFactory;
use Closure;
use Illuminate\Support\Facades\Log;

/**
 * One dump, restore or update of the databases at a time, whichever database it is. The worker of DatabaseQueue holds
 * the lock for as long as it runs, and the commands that dump and restore hold it for their whole run, so that what is
 * asked for in the app waits in the queue for whatever runs, instead of running into it. An update is to hold it too,
 * so that nothing restores a database between the dump of the update and its migrations.
 *
 * Each job also takes the lock of the database it works on (see AbstractDatabaseJob::lockDatabase()), which guards
 * the file of the dump. This one is above it, for the whole of an operation, also one made of several jobs, like
 * the nightly dump and its restore to rc.
 *
 * It is a flock, which the system drops when the process ends, also when it is killed. A process that holds it takes
 * it again at once, e.g. in a command run by a job of the worker.
 */
final class DatabaseOperationLock
{
    private const int ATTEMPTS = 10;
    private const int RETRY_MICROSECONDS = 100_000;

    /** @var ?resource the locked file, while this process holds the lock */
    private static $file = null;

    public static function path(): string
    {
        return DatabaseDumpHelper::getDatabaseDumpsPath() . '/operation.lock';
    }

    /**
     * Runs the action holding the lock.
     *
     * @template T
     * @param Closure(): T $action
     * @param ?Closure(): T $whenBusy run instead of the action when another process holds the lock, which without it
     *     is the db_busy exception
     * @return T
     */
    public static function hold(Closure $action, ?Closure $whenBusy = null): mixed
    {
        if (self::$file !== null) {
            return $action();
        }
        $file = self::take();
        if ($file === null) {
            if ($whenBusy !== null) {
                return $whenBusy();
            }
            ExceptionFactory::dbBusy()->throw();
        }
        self::$file = $file;
        try {
            return $action();
        } finally {
            self::$file = null;
            fclose($file);
        }
    }

    /**
     * Whether another process holds the lock now. It only answers for this moment, as the lock can be taken right
     * after, so it does not stand for taking it.
     */
    public static function isHeldElsewhere(): bool
    {
        return self::$file === null && DatabaseDumpHelper::isLocked(self::path());
    }

    /** @return ?resource the locked file, or null when another process holds the lock */
    private static function take()
    {
        $path = self::path();
        // The file holds nothing, but like everything in the directory of the dumps, it is the owner's only.
        $umask = umask(0077);
        try {
            $file = fopen($path, 'c');
        } finally {
            umask($umask);
        }
        if ($file === false) {
            Log::error("Cannot open the lock of the database operations '$path'");
            FatalExceptionFactory::unexpected()->throw();
        }
        // Checking whether the lock is held takes it for a moment (see isHeldElsewhere()), so a failure is retried
        // for a while.
        for ($attempt = 1; !flock($file, LOCK_EX | LOCK_NB); $attempt++) {
            if ($attempt === self::ATTEMPTS) {
                fclose($file);
                return null;
            }
            usleep(self::RETRY_MICROSECONDS);
        }
        return $file;
    }
}
