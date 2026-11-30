<?php

/** @noinspection PhpUnused */

namespace App\Console\Commands;

use App\Exceptions\ApiException;
use App\Http\Permissions\PermissionMiddleware;
use App\Http\Permissions\PermissionObjectCreator;
use App\Models\DbDump;
use App\Services\Database\DatabaseDumpHelper;
use App\Services\Database\DatabaseDumpsService;
use App\Services\Database\DatabaseDumpStatus;
use App\Services\Database\DatabaseOperationLock;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;
use Symfony\Component\Console\Output\OutputInterface;

class DatabaseRestoreCommand extends Command
{
    protected $signature = 'fz:db-restore
        {dump? : Id of the dump to restore without asking anything, e.g. by an update that failed}
        {--to= : With a dump id, the database to restore it to: prod or rc}';
    protected $description = 'Restore zipped database dump';

    public function handle(
        DatabaseDumpsService $service,
    ): int {
        $dumpId = $this->argument('dump');
        $to = $this->option('to');
        // Without asking, the database to overwrite is never assumed.
        if (($dumpId === null) !== ($to === null) || ($to !== null && $to !== 'prod' && $to !== 'rc')) {
            $this->error('A dump id goes with --to=prod or --to=rc', OutputInterface::VERBOSITY_QUIET);
            return self::INVALID;
        }
        if ($dumpId === null && !$this->input->isInteractive()) {
            $this->error(
                'Without a dump id, this command is interactive and cannot run with --no-interaction or --quiet',
                OutputInterface::VERBOSITY_QUIET,
            );
            return self::FAILURE;
        }
        DatabaseDumpHelper::checkDumpsEnabled();
        PermissionMiddleware::setPermissions(PermissionObjectCreator::makeSystem());

        if ($dumpId !== null) {
            return DatabaseOperationLock::hold(
                fn(): int => $this->restoreWithoutAsking($service, $dumpId, isToRc: $to === 'rc'),
            );
        }

        do {
            $isFromRc = 'b' === $this->choice('Use dump from', ['a' => 'prod', 'b' => 'rc'], 'a');
            $dumpsPage = 1;
            $dumpChoice = null;
            do {
                $lastDumps = DbDump::query()
                    ->where('is_from_rc', '=', $isFromRc)
                    ->orderByDesc('created_at')
                    ->whereIn('status', DatabaseDumpStatus::CREATE_OK)
                    ->forPage($dumpsPage, perPage: 20)
                    ->get()
                    ->mapWithKeys(fn(mixed $value, int $key) => [chr(ord('a') + $key) => $value]);

                if ($lastDumps->isEmpty()) {
                    $this->warn('There are no dumps');
                    break;
                }

                $dumpChoice = $this->choice(
                    'Select dump',
                    $lastDumps->toBase()->map(fn(DbDump $value): string => $value->name)->all()
                    + ['z' => '(show older dumps)'],
                    default: ($dumpsPage === 1) ? 'a' : 'z',
                );
                $dumpsPage++;
            } while ($dumpChoice === 'z');
        } while ($lastDumps->isEmpty());
        /** @var DbDump $dbDump */
        $dbDump = $lastDumps[$dumpChoice];

        $confirmed = false;
        do {
            $isToRc = 'b' === $this->choice('Restore to:', ['a' => 'prod', 'b' => 'rc'], 'b');
            if (!$isToRc) {
                $confirmed = $this->confirm('Are you sure to overwrite PROD?');
            }
        } while (!$isToRc && !$confirmed);

        $this->warn('Restore (overwrite) ' . ($isToRc ? 'RC' : 'PROD') . ' from ' . $dbDump->name);

        do {
            $confirmed = $this->confirm('Are you sure?');
        } while (!$confirmed);

        // Taken only now, so that the questions above do not hold up the queue. With the dump that a restore to prod
        // may need, so that nothing runs between the two.
        return DatabaseOperationLock::hold(function () use ($service, $dbDump, $isToRc): int {
            try {
                Bus::dispatchSync($service->restore($dbDump, $isToRc));
            } /** @noinspection PhpRedundantCatchClauseInspection */ catch (ApiException $exception) {
                if ($exception->errorCode === 'exception.db.no_fresh_prod_db_dumps') {
                    $this->warn('Cannot restore PROD - no fresh database dump');
                    if (!$this->confirm('Create dump and retry?', true)) {
                        return self::FAILURE;
                    }
                    Bus::dispatchSync($service->create(isFromRc: false));
                    Bus::dispatchSync($service->restore($dbDump, $isToRc));
                } else {
                    throw $exception;
                }
            }
            return self::SUCCESS;
        });
    }

    /** Restoring prod still needs a fresh dump of it (see DatabaseDumpsService::restore), which is not made here. */
    private function restoreWithoutAsking(DatabaseDumpsService $service, string $dumpId, bool $isToRc): int
    {
        /** @var ?DbDump $dbDump */
        $dbDump = DbDump::query()->find($dumpId);
        if ($dbDump === null) {
            $this->error("There is no dump $dumpId", OutputInterface::VERBOSITY_QUIET);
            return self::FAILURE;
        }
        Bus::dispatchSync($service->restore($dbDump, $isToRc));
        if ($dbDump->status !== DatabaseDumpStatus::created) {
            $this->error($dbDump->status->name, OutputInterface::VERBOSITY_QUIET);
            return self::FAILURE;
        }
        $this->line("{$dbDump->name} restored to " . ($isToRc ? 'rc' : 'prod'));
        return self::SUCCESS;
    }
}
