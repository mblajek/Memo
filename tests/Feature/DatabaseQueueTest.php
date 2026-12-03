<?php

namespace Tests\Feature;

use App\Console\Commands\DatabaseQueueWorkCommand;
use App\Exceptions\ApiFatalException;
use App\Http\Permissions\PermissionMiddleware;
use App\Models\DbDump;
use App\Services\Database\DatabaseDumpsService;
use App\Services\Database\DatabaseDumpStatus;
use App\Services\Database\DatabaseQueue;
use DateTimeImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use ReflectionProperty;
use Tests\Helpers\DbDumpsTrait;
use Tests\TestCase;
use Throwable;

/**
 * Dumps and restores asked for in the app, and the nightly dump, go through the queue and run in its worker, which
 * here is the one the scheduler starts, run in the test process.
 */
class DatabaseQueueTest extends TestCase
{
    use DatabaseTransactions;
    use DbDumpsTrait;

    private const string DUMP_NAME = 'memo_2026-01-01_10-00-00';
    private const string SQL = "CREATE TABLE t (a INT);\nINSERT INTO t VALUES (1);\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDbDumps();
        Config::set('app.db.rc_password', 'rc-secret');
        // Not as configured, for the nightly dump.
        Config::set('app.db.rc_restore', false);
    }

    protected function tearDown(): void
    {
        $this->tearDownDbDumps();
        parent::tearDown();
    }

    /**
     * Works the queue the way the scheduler does (see routes/console.php): in a process of its own, which has
     * none of the permissions of the request that queued the job.
     */
    private function work(): int
    {
        PermissionMiddleware::setPermissions(null);
        return Artisan::call(DatabaseQueueWorkCommand::SIGNATURE);
    }

    private function dumpStatus(string $dbDumpId): DatabaseDumpStatus
    {
        return DbDump::query()->findOrFail($dbDumpId)->status;
    }

    private function queuedJobs(): int
    {
        return DB::connection('queue')->table('jobs')->count();
    }

    private function failedJobs(): int
    {
        return DB::connection('queue')->table('failed_jobs')->count();
    }

    /** As the worker leaves the job when killed: taken, with its attempt counted, and still in the queue. */
    private function takeAsKilledWorker(int $secondsAgo): void
    {
        DB::connection('queue')->table('jobs')->update(['reserved_at' => time() - $secondsAgo, 'attempts' => 1]);
    }

    /** A queue that cannot be created, as its directory is missing. */
    private function breakQueue(): void
    {
        Config::set('database.connections.queue.database', "{$this->dumpsDir}/missing/queue.db");
        DB::purge('queue');
    }

    private function fakeDump(?string $runsPath = null): void
    {
        $this->fakeProgram(
            'mariadb-dump',
            ($runsPath ? "echo run >> '$runsPath'; " : '') . "printf '%s' '" . self::SQL . "'",
        );
    }

    public function testNoJobsBeforeTheFirstPush(): void
    {
        $this->assertFalse(DatabaseQueue::hasJobs());
        $this->assertFileDoesNotExist($this->queueFile);
    }

    public function testDumpRunsFromTheQueue(): void
    {
        $this->fakeDump();
        $job = (new DatabaseDumpsService())->create(isFromRc: false);
        DatabaseQueue::push($job);

        $this->assertTrue(DatabaseQueue::hasJobs());
        $this->assertSame('600', substr(sprintf('%o', fileperms($this->queueFile)), -3));
        $this->assertSame(DatabaseDumpStatus::creating, $this->dumpStatus($job->dbDump->id));

        $this->assertSame(0, $this->work());

        $this->assertFalse(DatabaseQueue::hasJobs());
        $this->assertSame(DatabaseDumpStatus::created, $this->dumpStatus($job->dbDump->id));
    }

    public function testRestoreRunsFromTheQueue(): void
    {
        $dumpId = $this->insertDbDump(self::DUMP_NAME);
        $this->createDumpZip(self::DUMP_NAME, self::SQL);
        $inputPath = $this->fakeOutputPath('input');
        $this->fakeProgram('mariadb', "cat > '$inputPath'");
        DatabaseQueue::push((new DatabaseDumpsService())->restore(DbDump::query()->findOrFail($dumpId), isToRc: true));
        $this->assertSame(DatabaseDumpStatus::restoring, $this->dumpStatus($dumpId));

        $this->work();

        $this->assertFalse(DatabaseQueue::hasJobs());
        $this->assertSame(DatabaseDumpStatus::created, $this->dumpStatus($dumpId));
        $this->assertNotNull(DbDump::query()->findOrFail($dumpId)->restored_rc_at);
        $this->assertStringEqualsFile($inputPath, self::SQL);
    }

    public function testFailedRestoreIsNotRepeated(): void
    {
        $dumpId = $this->insertDbDump(self::DUMP_NAME);
        $this->createDumpZip(self::DUMP_NAME, self::SQL);
        $runsPath = $this->fakeOutputPath('runs');
        $this->fakeProgram('mariadb', "cat > /dev/null; echo run >> '$runsPath'; exit 1");
        DatabaseQueue::push((new DatabaseDumpsService())->restore(DbDump::query()->findOrFail($dumpId), isToRc: true));

        $this->work();
        $this->work();

        $this->assertFalse(DatabaseQueue::hasJobs());
        $this->assertSame(1, $this->failedJobs());
        $this->assertSame(DatabaseDumpStatus::restore_error, $this->dumpStatus($dumpId));
        $this->assertStringEqualsFile($runsPath, "run\n");
    }

    public function testQueuedRestoreToProdRunsOnlyRightAfterDump(): void
    {
        $dumpId = $this->insertDbDump(self::DUMP_NAME);
        $this->createDumpZip(self::DUMP_NAME, self::SQL);
        // The dump that allowed the restore when it was asked for.
        DB::connection('db_dumps')->table('db_dumps')->where('id', $dumpId)
            ->update(['created_at' => new DateTimeImmutable('-1 minute')]);
        $inputPath = $this->fakeOutputPath('input');
        $this->fakeProgram('mariadb', "cat > '$inputPath'");
        DatabaseQueue::push((new DatabaseDumpsService())->restore(DbDump::query()->findOrFail($dumpId), isToRc: false));
        // While the restore waited, e.g. for a worker busy with something else.
        DB::connection('db_dumps')->table('db_dumps')->where('id', $dumpId)
            ->update(['created_at' => new DateTimeImmutable('-1 hour')]);

        $this->work();

        $this->assertSame(DatabaseDumpStatus::restore_error, $this->dumpStatus($dumpId));
        $this->assertNull(DbDump::query()->findOrFail($dumpId)->restored_prod_at);
        $this->assertFileDoesNotExist($inputPath);
    }

    public function testDumpThatCannotBeQueuedIsFailed(): void
    {
        $this->breakQueue();
        $job = (new DatabaseDumpsService())->create(isFromRc: false);

        try {
            DatabaseQueue::push($job);
            $this->fail('No exception thrown');
        } catch (Throwable) {
        }
        $this->assertSame(DatabaseDumpStatus::create_error, $this->dumpStatus($job->dbDump->id));
    }

    public function testNoWorkerStartsWhileAnotherRuns(): void
    {
        DatabaseQueue::push((new DatabaseDumpsService())->create(isFromRc: false));
        $this->takeAsKilledWorker(secondsAgo: 60);
        $lock = $this->holdOperationLock();
        try {
            $this->assertFalse(DatabaseQueue::hasJobs());
        } finally {
            fclose($lock);
        }
    }

    public function testWorkerLeavesQueueAloneWhileAnotherOperationRuns(): void
    {
        $runsPath = $this->fakeOutputPath('runs');
        $this->fakeDump($runsPath);
        $job = (new DatabaseDumpsService())->create(isFromRc: false);
        DatabaseQueue::push($job);
        $lock = $this->holdOperationLock();
        try {
            $this->assertSame(0, $this->work());
        } finally {
            fclose($lock);
        }

        $this->assertSame(1, $this->queuedJobs());
        $this->assertSame(DatabaseDumpStatus::creating, $this->dumpStatus($job->dbDump->id));
        $this->assertFileDoesNotExist($runsPath);
    }

    public function testDumpOfKilledWorkerIsFailedAtOnceNotRepeated(): void
    {
        $runsPath = $this->fakeOutputPath('runs');
        $this->fakeDump($runsPath);
        $job = (new DatabaseDumpsService())->create(isFromRc: false);
        DatabaseQueue::push($job);
        // Long before retry_after, as no worker holds the lock.
        $this->takeAsKilledWorker(secondsAgo: 60);

        $this->assertTrue(DatabaseQueue::hasJobs());
        $this->work();

        $this->assertFalse(DatabaseQueue::hasJobs());
        $this->assertSame(1, $this->failedJobs());
        $this->assertSame(DatabaseDumpStatus::create_error, $this->dumpStatus($job->dbDump->id));
        $this->assertFileDoesNotExist($runsPath);
    }

    public function testNightlyDumpRunsFromTheQueue(): void
    {
        Config::set('app.db.rc_restore', true);
        $this->fakeDump();
        $inputPath = $this->fakeOutputPath('input');
        $this->fakeProgram('mariadb', "cat > '$inputPath'");

        DatabaseQueue::pushNightlyDump();

        $this->assertSame(0, DbDump::query()->count());
        $this->assertTrue(DatabaseQueue::hasJobs());
        $this->work();

        $this->assertFalse(DatabaseQueue::hasJobs());
        $this->assertSame(0, $this->failedJobs());
        /** @var DbDump $dbDump */
        $dbDump = DbDump::query()->sole();
        $this->assertSame(DatabaseDumpStatus::created, $dbDump->status);
        $this->assertNotNull($dbDump->restored_rc_at);
        $this->assertStringEqualsFile($inputPath, self::SQL);
    }

    public function testNightlyDumpThatFailsIsAFailedJob(): void
    {
        $this->fakeProgram('mariadb-dump', 'exit 1');

        DatabaseQueue::pushNightlyDump();
        $this->work();

        $this->assertSame(1, $this->failedJobs());
        $this->assertSame(DatabaseDumpStatus::create_error, DbDump::query()->sole()->status);
    }

    public function testNightlyDumpIsMadeRightAwayWithoutTheQueue(): void
    {
        Exceptions::fake();
        $this->fakeDump();
        $this->breakQueue();

        DatabaseQueue::pushNightlyDump();

        $this->assertSame(DatabaseDumpStatus::created, DbDump::query()->sole()->status);
        Exceptions::assertReportedCount(1);
    }

    public function testDumpRunsAtOnceWithoutTheQueue(): void
    {
        Config::set('app.db.queue_sync', true);
        $this->fakeDump();
        $job = (new DatabaseDumpsService())->create(isFromRc: false);

        DatabaseQueue::push($job);

        $this->assertSame(DatabaseDumpStatus::created, $this->dumpStatus($job->dbDump->id));
        $this->assertFileDoesNotExist($this->queueFile);
        $this->assertFalse(DatabaseQueue::hasJobs());
    }

    public function testDumpAskedForInTheAppRunsAtOnceWithoutTheQueue(): void
    {
        Config::set('app.db.queue_sync', true);
        $this->fakeDump();

        $response = $this->postJson('/api/v1/admin/db-dump', ['isFromRc' => false]);

        $response->assertOk();
        $this->assertSame(DatabaseDumpStatus::created, $this->dumpStatus($response->json('data.id')));
        $this->assertFileDoesNotExist($this->queueFile);
    }

    /** In the web server, the job runs when the app terminates, after the response was sent. */
    public function testDumpAskedForInTheWebServerRunsAfterTheResponseWithoutTheQueue(): void
    {
        Config::set('app.db.queue_sync', true);
        $this->fakeDump();
        $job = (new DatabaseDumpsService())->create(isFromRc: false);
        $runningInConsole = new ReflectionProperty($this->app, 'isRunningInConsole');
        $runningInConsole->setValue($this->app, false);
        try {
            DatabaseQueue::push($job);
        } finally {
            $runningInConsole->setValue($this->app, null);
        }
        $this->assertSame(DatabaseDumpStatus::creating, $this->dumpStatus($job->dbDump->id));

        $this->app->terminate();

        $this->assertSame(DatabaseDumpStatus::created, $this->dumpStatus($job->dbDump->id));
    }

    public function testRestoreRunsAtOnceWithoutTheQueue(): void
    {
        Config::set('app.db.queue_sync', true);
        $dumpId = $this->insertDbDump(self::DUMP_NAME);
        $this->createDumpZip(self::DUMP_NAME, self::SQL);
        $inputPath = $this->fakeOutputPath('input');
        $this->fakeProgram('mariadb', "cat > '$inputPath'");

        DatabaseQueue::push((new DatabaseDumpsService())->restore(DbDump::query()->findOrFail($dumpId), isToRc: true));

        $this->assertSame(DatabaseDumpStatus::created, $this->dumpStatus($dumpId));
        $this->assertNotNull(DbDump::query()->findOrFail($dumpId)->restored_rc_at);
        $this->assertStringEqualsFile($inputPath, self::SQL);
    }

    /** The job would run after the response, where the error could not be told. */
    public function testBusyDatabaseIsToldBeforeAnythingIsSavedWithoutTheQueue(): void
    {
        Config::set('app.db.queue_sync', true);
        $dumpId = $this->insertDbDump(self::DUMP_NAME);
        $lock = $this->holdOperationLock();
        try {
            $this->postJson('/api/v1/admin/db-dump', ['isFromRc' => false])->assertStatus(409)
                ->assertJsonPath('errors.0.code', 'exception.db.db_busy');
            $this->postJson("/api/v1/admin/db-dump/$dumpId/restore", ['isToRc' => true])->assertStatus(409)
                ->assertJsonPath('errors.0.code', 'exception.db.db_busy');
        } finally {
            fclose($lock);
        }
        $this->assertSame([DatabaseDumpStatus::created], DbDump::query()->pluck('status')->all());
    }

    /** Through the queue, the same job waits instead. */
    public function testJobIsFailedWhenTheLockIsTakenInBetweenWithoutTheQueue(): void
    {
        Config::set('app.db.queue_sync', true);
        $runsPath = $this->fakeOutputPath('runs');
        $this->fakeDump($runsPath);
        $job = (new DatabaseDumpsService())->create(isFromRc: false);
        $lock = $this->holdOperationLock();
        try {
            DatabaseQueue::push($job);
        } finally {
            fclose($lock);
        }

        $this->assertSame(DatabaseDumpStatus::create_error, $this->dumpStatus($job->dbDump->id));
        $this->assertFileDoesNotExist($runsPath);
    }

    /** As nobody waits for it after the response. */
    public function testFailedJobIsReportedNotThrownWithoutTheQueue(): void
    {
        Config::set('app.db.queue_sync', true);
        Exceptions::fake();
        $this->fakeProgram('mariadb-dump', 'exit 1');
        $job = (new DatabaseDumpsService())->create(isFromRc: false);

        DatabaseQueue::push($job);

        $this->assertSame(DatabaseDumpStatus::create_error, $this->dumpStatus($job->dbDump->id));
        Exceptions::assertReported(ApiFatalException::class);
    }

    public function testNightlyDumpRunsAtOnceWithoutTheQueue(): void
    {
        Config::set('app.db.queue_sync', true);
        Exceptions::fake();
        $this->fakeDump();

        DatabaseQueue::pushNightlyDump();

        $this->assertSame(DatabaseDumpStatus::created, DbDump::query()->sole()->status);
        $this->assertFileDoesNotExist($this->queueFile);
        Exceptions::assertNothingReported();
    }

    private function workerEvent(): Event
    {
        $events = array_filter(
            $this->app->make(Schedule::class)->events(),
            fn(Event $event): bool => str_contains($event->command ?? '', DatabaseQueueWorkCommand::SIGNATURE),
        );
        $this->assertCount(1, $events);
        return reset($events);
    }

    public function testSchedulerStartsWorkerOnlyWhenThereAreJobs(): void
    {
        $event = $this->workerEvent();
        $this->assertFalse($event->filtersPass($this->app));

        DatabaseQueue::push((new DatabaseDumpsService())->create(isFromRc: false));

        $this->assertTrue($event->filtersPass($this->app));
    }

    /** Thrown, it would end the whole run of the scheduler, with the nightly dump. */
    public function testBrokenQueueDoesNotStopTheScheduler(): void
    {
        Exceptions::fake();
        file_put_contents($this->queueFile, 'not a database');

        $this->assertFalse($this->workerEvent()->filtersPass($this->app));
        Exceptions::assertReportedCount(1);
    }
}
