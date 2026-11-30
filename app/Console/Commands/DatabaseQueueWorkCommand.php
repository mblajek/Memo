<?php

/** @noinspection PhpUnused */

namespace App\Console\Commands;

use App\Services\Database\DatabaseDumpHelper;
use App\Services\Database\DatabaseOperationLock;
use App\Services\Database\DatabaseQueue;
use Illuminate\Console\Command;

/**
 * The worker of DatabaseQueue, which the scheduler starts while there are jobs (see routes/console.php). It works
 * the queue holding the lock of the operations, so that only one worker runs, its jobs run one by one in the order
 * they were queued, and none while a command dumps or restores. The queue is not to be worked by queue:work itself,
 * which holds no lock.
 */
class DatabaseQueueWorkCommand extends Command
{
    public const string SIGNATURE = 'fz:db-queue-work';

    protected $signature = self::SIGNATURE;
    protected $description = 'Run the queued dumps and restores, unless another worker, dump or restore is running';

    public function handle(): int
    {
        DatabaseDumpHelper::checkDumpsEnabled();
        return DatabaseOperationLock::hold(
            function (): int {
                DatabaseQueue::expireReservations();
                // Until the queue is empty, so that no worker keeps the code of an earlier version after an update.
                // One attempt, as a restore must not be repeated by itself. No timeout, as a dump takes as long as
                // it takes.
                return $this->call('queue:work', [
                    'connection' => DatabaseQueue::QUEUE_CONNECTION,
                    '--stop-when-empty' => true,
                    '--tries' => 1,
                    '--timeout' => 0,
                ]);
            },
            // Whatever holds the lock is running, and the scheduler starts a worker again in a minute.
            whenBusy: fn(): int => self::SUCCESS,
        );
    }
}
