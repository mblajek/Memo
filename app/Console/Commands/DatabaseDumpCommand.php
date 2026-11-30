<?php

/** @noinspection PhpUnused */

namespace App\Console\Commands;

use App\Http\Permissions\PermissionMiddleware;
use App\Http\Permissions\PermissionObjectCreator;
use App\Models\DbDump;
use App\Services\Database\DatabaseDumpHelper;
use App\Services\Database\DatabaseDumpsService;
use App\Services\Database\DatabaseDumpStatus;
use App\Services\Database\DatabaseOperationLock;
use App\Services\Database\DatabaseQueue;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Symfony\Component\Console\Output\OutputInterface;

class DatabaseDumpCommand extends Command
{
    public const string NAME = 'fz:db-dump';

    protected $signature = self::NAME . '
        {mode}
        {--id : On success, print only the id of the dump, e.g. for an update to restore it if it fails}';
    protected $description = 'Make zipped database dump with password';

    public function handle(DatabaseDumpsService $databaseDumpService): int
    {
        DatabaseDumpHelper::checkDumpsEnabled();

        $env = $this->argument('mode');
        if ($env !== 'rc' && $env !== 'prod' && $env !== 'std' && $env !== 'auto') {
            $this->warn(
                "Invalid mode '$env', options:"
                . "\n  'rc', 'prod', 'std' (dump prod and restore to rc),"
                . "\n  'auto' (dump prod and restore to rc if configured)",
            );
            return self::INVALID;
        }
        $restoreRc = ($env === 'std') || ($env === 'auto' && Config::boolean('app.db.rc_restore'));
        $isFromRc = ($env === 'rc');

        PermissionMiddleware::setPermissions(PermissionObjectCreator::makeSystem());
        // For the dump and the restore to rc together, so that nothing runs in between.
        return DatabaseOperationLock::hold(
            fn(): int => $this->dump($databaseDumpService, isFromRc: $isFromRc, restoreRc: $restoreRc),
        );
    }

    private function dump(DatabaseDumpsService $databaseDumpService, bool $isFromRc, bool $restoreRc): int
    {
        $this->failAbandonedDumps();

        $dbDumpJob = $databaseDumpService->create(isFromRc: $isFromRc);
        Bus::dispatchSync($dbDumpJob);
        $dbDump = $dbDumpJob->dbDump;

        if ($dbDump->status !== DatabaseDumpStatus::created) {
            $this->error($dbDump->status->name, OutputInterface::VERBOSITY_QUIET);
            return self::FAILURE;
        }
        $printId = $this->option('id');
        if (!$printId) {
            $this->line(
                "{$dbDump->name} {$dbDump->status->name}"
                . ($dbDump->is_backuped ? ' and backuped' : ''),
            );
        }

        if ($restoreRc) {
            $dbRestoreJob = $databaseDumpService->restore($dbDump, isToRc: true);
            Bus::dispatchSync($dbRestoreJob);

            if ($dbDump->status !== DatabaseDumpStatus::created) {
                $this->error($dbDump->status->name, OutputInterface::VERBOSITY_QUIET);
                return self::FAILURE;
            }
            if (!$printId) {
                $this->line(' ... and restored to rc');
            }
        }

        if ($printId) {
            // Also with --quiet, as a script that asks for the id needs nothing else.
            $this->line($dbDump->id, verbosity: OutputInterface::VERBOSITY_QUIET);
        }
        return self::SUCCESS;
    }

    /**
     * A job that gets killed leaves its row creating or restoring forever, so such rows are marked as failed here.
     * Under the lock of the operations, no other job is running, so only the rows of the jobs in the queue are left
     * alone: those wait for its worker, which also fails them itself if their worker got killed.
     */
    private function failAbandonedDumps(): void
    {
        $queuedIds = DatabaseQueue::queuedDbDumpIds();
        foreach ([
            [DatabaseDumpStatus::creating, DatabaseDumpStatus::create_error],
            [DatabaseDumpStatus::restoring, DatabaseDumpStatus::restore_error],
        ] as [$runningStatus, $errorStatus]) {
            DbDump::query()
                ->where('status', $runningStatus)
                ->whereNotIn('id', $queuedIds)
                ->update(['status' => $errorStatus]);
        }
    }
}
