<?php

namespace Tests\Feature;

use App\Exceptions\ApiException;
use App\Models\DbDump;
use App\Services\Database\DatabaseDumpStatus;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Helpers\DbDumpsTrait;
use Tests\TestCase;
use Throwable;

/** The commands as a script uses them: a dump that tells its id, and a restore of it without questions. */
class DatabaseRestoreCommandTest extends TestCase
{
    use DatabaseTransactions;
    use DbDumpsTrait;

    private const string SQL = 'CREATE TABLE t (a INT);';

    private string $inputPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDbDumps();
        Config::set('app.db.rc_password', 'rc-secret');
        $this->fakeProgram('mariadb-dump', "printf '%s' '" . self::SQL . "'");
        $this->inputPath = $this->fakeOutputPath('input');
        $this->fakeProgram('mariadb', "cat > '{$this->inputPath}'");
    }

    protected function tearDown(): void
    {
        $this->tearDownDbDumps();
        parent::tearDown();
    }

    /** @return array{int, string} the exit code and the output */
    private function runCommand(string $command, array $parameters): array
    {
        $code = Artisan::call($command, $parameters + ['--no-interaction' => true]);
        return [$code, Artisan::output()];
    }

    private function dump(bool $quiet = false): string
    {
        [$code, $output] = $this->runCommand(
            'fz:db-dump',
            ['mode' => 'prod', '--id' => true] + ($quiet ? ['--quiet' => true] : []),
        );
        $this->assertSame(0, $code);
        $id = trim($output);
        $this->assertTrue(Str::isUuid($id), "Not only the id: $output");
        return $id;
    }

    public function testDumpPrintsItsIdAlsoWhenQuiet(): void
    {
        $id = $this->dump(quiet: true);

        $this->assertSame(DatabaseDumpStatus::created, DbDump::query()->findOrFail($id)->status);
    }

    public function testRestoresDumpToProdWithoutAsking(): void
    {
        $id = $this->dump();

        [$code, $output] = $this->runCommand('fz:db-restore', ['dump' => $id, '--to' => 'prod']);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('restored to prod', $output);
        $this->assertStringEqualsFile($this->inputPath, self::SQL);
        $dbDump = DbDump::query()->findOrFail($id);
        $this->assertSame(DatabaseDumpStatus::created, $dbDump->status);
        $this->assertNotNull($dbDump->restored_prod_at);
        $this->assertNull($dbDump->restored_rc_at);
    }

    public function testRestoresDumpToRcWithoutAsking(): void
    {
        $id = $this->dump();

        [$code, $output] = $this->runCommand('fz:db-restore', ['dump' => $id, '--to' => 'rc']);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('restored to rc', $output);
        $this->assertNotNull(DbDump::query()->findOrFail($id)->restored_rc_at);
    }

    /** @return array<string, array{array<string, string>}> */
    public static function invalidTargetProvider(): array
    {
        return [
            'no target' => [[]],
            'unknown target' => [['--to' => 'production']],
        ];
    }

    /** Without asking, the database to overwrite is never assumed. */
    #[DataProvider('invalidTargetProvider')]
    public function testDumpIdNeedsTarget(array $target): void
    {
        $id = $this->dump();

        [$code] = $this->runCommand('fz:db-restore', ['dump' => $id] + $target);

        $this->assertSame(2, $code);
        $this->assertFileDoesNotExist($this->inputPath);
        $this->assertSame(DatabaseDumpStatus::created, DbDump::query()->findOrFail($id)->status);
    }

    public function testTargetNeedsDumpId(): void
    {
        [$code] = $this->runCommand('fz:db-restore', ['--to' => 'rc']);

        $this->assertSame(2, $code);
    }

    public function testFailsForUnknownDump(): void
    {
        [$code, $output] = $this->runCommand('fz:db-restore', ['dump' => Str::uuid()->toString(), '--to' => 'rc']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('There is no dump', $output);
        $this->assertFileDoesNotExist($this->inputPath);
    }

    public function testRestoreToProdStillNeedsFreshDump(): void
    {
        $id = $this->insertDbDump('memo_2026-01-01_10-00-00');
        $this->createDumpZip('memo_2026-01-01_10-00-00', self::SQL);

        try {
            $this->runCommand('fz:db-restore', ['dump' => $id, '--to' => 'prod']);
            $this->fail('No exception thrown');
        } catch (ApiException $e) {
            $this->assertSame('exception.db.no_fresh_prod_db_dumps', $e->errorCode);
        }
        $this->assertFileDoesNotExist($this->inputPath);
    }

    public function testRefusesWhileAnotherOperationRuns(): void
    {
        $id = $this->dump();
        $lock = $this->holdOperationLock();
        try {
            $this->runCommand('fz:db-restore', ['dump' => $id, '--to' => 'rc']);
            $this->fail('No exception thrown');
        } catch (ApiException $e) {
            $this->assertSame('exception.db.db_busy', $e->errorCode);
        } finally {
            fclose($lock);
        }
        $this->assertSame(DatabaseDumpStatus::created, DbDump::query()->findOrFail($id)->status);
        $this->assertFileDoesNotExist($this->inputPath);
    }

    public function testFailsWhenRestoreFails(): void
    {
        $id = $this->dump();
        $this->fakeProgram('mariadb', 'cat > /dev/null; exit 1');

        // The job rethrows what failed, which run from the command line ends it with a non-zero code.
        $thrown = null;
        try {
            $this->runCommand('fz:db-restore', ['dump' => $id, '--to' => 'prod']);
        } catch (Throwable $e) {
            $thrown = $e;
        }
        $this->assertNotNull($thrown);
        $this->assertSame(DatabaseDumpStatus::restore_error, DbDump::query()->findOrFail($id)->status);
    }
}
