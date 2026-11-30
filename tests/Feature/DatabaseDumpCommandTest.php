<?php

namespace Tests\Feature;

use App\Exceptions\ApiException;
use App\Models\DbDump;
use App\Services\Database\DatabaseDumpsService;
use App\Services\Database\DatabaseDumpStatus;
use App\Services\Database\DatabaseQueue;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Helpers\DbDumpsTrait;
use Tests\TestCase;

class DatabaseDumpCommandTest extends TestCase
{
    use DatabaseTransactions;
    use DbDumpsTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDbDumps();
        $this->fakeProgram('mariadb-dump', "printf '%s' 'CREATE TABLE t (a INT);'");
    }

    protected function tearDown(): void
    {
        $this->tearDownDbDumps();
        parent::tearDown();
    }

    private function insertRunningDbDump(DatabaseDumpStatus $status, bool $isFromRc): string
    {
        $id = $this->insertDbDump('memo_2026-01-01_10-00-00');
        DB::connection('db_dumps')->table('db_dumps')->where('id', $id)
            ->update(['status' => $status->name, 'is_from_rc' => $isFromRc]);
        return $id;
    }

    private function statusOf(string $id): DatabaseDumpStatus
    {
        return DbDump::query()->findOrFail($id)->status;
    }

    public function testMarksRowsLeftByKilledJobsAsFailed(): void
    {
        $creatingProd = $this->insertRunningDbDump(DatabaseDumpStatus::creating, isFromRc: false);
        $creatingRc = $this->insertRunningDbDump(DatabaseDumpStatus::creating, isFromRc: true);
        $restoring = $this->insertRunningDbDump(DatabaseDumpStatus::restoring, isFromRc: false);

        $this->artisan('fz:db-dump', ['mode' => 'prod'])->assertSuccessful();

        $this->assertSame(DatabaseDumpStatus::create_error, $this->statusOf($creatingProd));
        $this->assertSame(DatabaseDumpStatus::create_error, $this->statusOf($creatingRc));
        $this->assertSame(DatabaseDumpStatus::restore_error, $this->statusOf($restoring));
    }

    public function testLeavesRowsOfQueuedJobsAlone(): void
    {
        $service = new DatabaseDumpsService();
        $queuedDump = $service->create(isFromRc: false);
        DatabaseQueue::push($queuedDump);
        $queuedRestore = $service->restore(
            DbDump::query()->findOrFail($this->insertDbDump('memo_2026-01-01_10-00-00')),
            isToRc: true,
        );
        DatabaseQueue::push($queuedRestore);
        $creating = $this->insertRunningDbDump(DatabaseDumpStatus::creating, isFromRc: false);
        $restoring = $this->insertRunningDbDump(DatabaseDumpStatus::restoring, isFromRc: false);

        $this->artisan('fz:db-dump', ['mode' => 'prod'])->assertSuccessful();

        // They wait for the worker of the queue.
        $this->assertSame(DatabaseDumpStatus::creating, $this->statusOf($queuedDump->dbDump->id));
        $this->assertSame(DatabaseDumpStatus::restoring, $this->statusOf($queuedRestore->dbDump->id));
        $this->assertSame(DatabaseDumpStatus::create_error, $this->statusOf($creating));
        $this->assertSame(DatabaseDumpStatus::restore_error, $this->statusOf($restoring));
    }

    public function testRefusesWhileAnotherOperationRuns(): void
    {
        // A row of the operation that runs, which is not to be taken for one left by a killed job.
        $creating = $this->insertRunningDbDump(DatabaseDumpStatus::creating, isFromRc: false);
        $lock = $this->holdOperationLock();
        try {
            Artisan::call('fz:db-dump', ['mode' => 'prod']);
            $this->fail('No exception thrown');
        } catch (ApiException $e) {
            $this->assertSame('exception.db.db_busy', $e->errorCode);
        } finally {
            fclose($lock);
        }

        $this->assertSame(1, DbDump::query()->count());
        $this->assertSame(DatabaseDumpStatus::creating, $this->statusOf($creating));
    }
}
