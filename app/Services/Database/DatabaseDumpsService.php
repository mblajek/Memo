<?php

namespace App\Services\Database;

use App\Exceptions\ExceptionFactory;
use App\Models\DbDump;
use App\Services\Database\Jobs\DatabaseDumpJob;
use App\Services\Database\Jobs\DatabaseRestoreJob;
use App\Utils\AppVersion;

/**
 * Whether the database is busy is not asked here: asked for in the app, the job waits in the queue for whatever runs,
 * and the commands that run it right away hold the lock of the operations, see DatabaseOperationLock.
 */
class DatabaseDumpsService
{
    public function create(bool $isFromRc): DatabaseDumpJob
    {
        DatabaseDumpHelper::checkDumpsEnabled();

        $dbDump = new DbDump();
        $dbDump->status = DatabaseDumpStatus::creating;
        $dbDump->app_version = AppVersion::get();
        $dbDump->is_from_rc = $isFromRc;
        $dbDump->is_backuped = false;
        $dbDump->saveOrFail();

        return new DatabaseDumpJob($dbDump);
    }

    public function restore(DbDump $dbDump, bool $isToRc): DatabaseRestoreJob
    {
        DatabaseDumpHelper::checkDumpsEnabled();

        if (!in_array($dbDump->status, DatabaseDumpStatus::CREATE_OK, strict: true)) {
            ExceptionFactory::invalidDbDumpStatus(status: $dbDump->status)->throw();
        }
        if (!$isToRc) {
            DatabaseDumpHelper::checkFreshProdDump();
        }

        $dbDump->status = DatabaseDumpStatus::restoring;
        $dbDump->saveOrFail();

        return new DatabaseRestoreJob($dbDump, $isToRc);
    }
}
