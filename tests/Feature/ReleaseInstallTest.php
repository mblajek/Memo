<?php

namespace Tests\Feature;

use App\Console\Commands\ReleaseInstallCommand;
use App\Exceptions\ApiException;
use App\Http\Permissions\PermissionMiddleware;
use App\Http\Permissions\PermissionObjectCreator;
use App\Models\User;
use App\Services\Release\Release;
use App\Services\Release\ReleaseInstaller;
use App\Services\Release\ReleaseInstallState;
use App\Utils\ReleaseSignature;
use FilesystemIterator;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\Helpers\DbDumpsTrait;
use Tests\TestCase;
use ZipArchive;

/**
 * The install of releases, on an app made up in a temporary directory, whose artisan only notes how it was run.
 * The releases are served by a faked server.
 */
class ReleaseInstallTest extends TestCase
{
    use DatabaseTransactions;
    use DbDumpsTrait;

    private const string BASE_URL = 'https://releases.test/memo-release/';
    private const string URL = '/api/v1/admin/developer/release';
    private const string ENV = "APP_NAME=test\nDB_PASSWORD=secret\n";

    /** Notes its arguments next to itself, and fails when told so by a file next to it. */
    private const string ARTISAN = <<<'PHP'
        <?php
        $arguments = array_slice($argv, 1);
        file_put_contents(__DIR__ . '/artisan.log', implode(' ', $arguments) . "\n", FILE_APPEND);
        if (is_file(__DIR__ . "/fail-{$arguments[0]}")) {
            echo "Cannot {$arguments[0]}\n";
            exit(1);
        }
        echo "Ran {$arguments[0]}\n";
        PHP;

    private string $homeDir;
    private string $appDir;
    private string $workDir;
    private string $secretKey;
    /** @var array<string, mixed> what the faked server serves, by the end of the address */
    private array $served = [];
    private bool $serverDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDbDumps();

        $this->homeDir = sys_get_temp_dir() . '/release_test_' . Str::random(8);
        $this->appDir = "$this->homeDir/memo";
        $this->workDir = "$this->homeDir/memo-releases";
        $this->writeApp($this->appDir, '0.23.1', ['artisan' => self::ARTISAN]);
        file_put_contents("$this->appDir/.env", self::ENV);
        chmod("$this->appDir/.env", 0600);
        chmod($this->appDir, 0750);

        $this->secretKey = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        Config::set('app.release_public_key', ReleaseSignature::publicKeyOf($this->secretKey));
        Config::set('app.releases_url', self::BASE_URL . '?after={{v}}&type=prod');
        $this->app->bind(ReleaseInstaller::class, fn() => new ReleaseInstaller(
            $this->appDir,
            $this->workDir,
            Config::string('app.release_public_key'),
        ));

        Http::fake(function ($request) {
            if ($this->serverDown) {
                return Http::response('Down', 503);
            }
            $path = substr($request->url(), strlen(self::BASE_URL));
            $list = str_starts_with($path, '?');
            if (!$list && !array_key_exists($path, $this->served)) {
                return Http::response('Not found', 404);
            }
            return Http::response($list ? array_values($this->served['list'] ?? []) : $this->served[$path]);
        });
    }

    protected function tearDown(): void
    {
        (new Filesystem())->deleteDirectory($this->homeDir);
        $this->tearDownDbDumps();
        parent::tearDown();
    }

    /** @param array<string, string> $files */
    private function writeApp(string $dir, string $version, array $files): void
    {
        mkdir("$dir/storage/app", recursive: true);
        file_put_contents("$dir/storage/app/app-version.txt", "$version\n");
        foreach ($files as $name => $content) {
            file_put_contents("$dir/$name", $content);
        }
    }

    /**
     * Builds the archive of a release, as build_release.php does, and serves it, with its entry on the list, which
     * holds its signature.
     *
     * @param array<string, string> $files more files of the app
     */
    private function serveRelease(
        string $version,
        array $files = [],
        ?string $versionInArchive = null,
        ?string $signedVersion = null,
        ?string $secretKey = null,
    ): void {
        $buildDir = "$this->homeDir/build";
        $appDir = "$buildDir/memo-$version";
        $this->writeApp($appDir, $versionInArchive ?? $version, ['artisan' => self::ARTISAN, ...$files]);

        $archive = "$buildDir/memo-$version.zip";
        $zip = new ZipArchive();
        $zip->open($archive, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($appDir, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $zip->addFile($file->getPathname(), substr($file->getPathname(), strlen("$buildDir/")));
        }
        $zip->close();

        $this->served["memo-$version.zip"] = file_get_contents($archive);
        $this->served['list'][$version] = [
            'version' => $version,
            'url' => "memo-$version.zip",
            'signature' => ReleaseSignature::sign($archive, $signedVersion ?? $version, $secretKey ?? $this->secretKey),
            'type' => 'prod',
        ];
    }

    private function installedVersion(): string
    {
        return trim(file_get_contents("$this->appDir/storage/app/app-version.txt"));
    }

    /** @return list<string> */
    private function workDirEntries(): array
    {
        return is_dir($this->workDir) ? array_values(array_diff(scandir($this->workDir), ['.', '..'])) : [];
    }

    private function requestInstall(string $version): void
    {
        // As the app asks for it, from the entry on the list. Without one, as for an archive that is not served.
        $release = isset($this->served['list'][$version])
            ? Release::fromEntry($this->served['list'][$version], self::BASE_URL)
            : new Release($version, self::BASE_URL . "memo-$version.zip", base64_encode(str_repeat("\0", 64)));
        ReleaseInstallState::request($release, User::SYSTEM);
    }

    private function runRequested(): int
    {
        return Artisan::call(ReleaseInstallCommand::SIGNATURE, ['--requested' => true]);
    }

    private function actAsDeveloper(bool $developer = true): void
    {
        $creator = new PermissionObjectCreator();
        $creator->user = User::query()->findOrFail(User::SYSTEM);
        $creator->loggedIn = true;
        $creator->verified = true;
        $creator->globalAdmin = true;
        $creator->developer = $developer;
        PermissionMiddleware::setPermissions($creator->getPermissionObject());
    }

    private function assertError(TestResponse $response, int $status, string $code): void
    {
        $response->assertStatus($status);
        self::assertSame($code, $response->json('errors')[0]['code']);
    }

    public function testInstallsTheRequestedRelease(): void
    {
        $this->serveRelease('0.23.2');
        $this->requestInstall('0.23.2');

        self::assertSame(0, $this->runRequested());

        self::assertSame('0.23.2', $this->installedVersion());
        self::assertSame(self::ENV, file_get_contents("$this->appDir/.env"));
        self::assertSame(0600, fileperms("$this->appDir/.env") & 07777);
        self::assertSame(0750, fileperms($this->appDir) & 07777);
        self::assertSame(
            "migrate:status --no-interaction\nmigrate --force --no-interaction\n",
            file_get_contents("$this->appDir/artisan.log"),
        );

        $state = ReleaseInstallState::read();
        self::assertSame(ReleaseInstallState::INSTALLED, $state['status']);
        self::assertSame('0.23.2', $state['version']);
        self::assertSame(User::SYSTEM, $state['requestedBy']);
        // Only the previous code is left, with its .env, and nothing of the archive.
        self::assertSame([basename($state['previousDir'])], $this->workDirEntries());
        self::assertStringStartsWith('previous-0.23.1-', basename($state['previousDir']));
        self::assertSame('0.23.1', trim(file_get_contents("{$state['previousDir']}/storage/app/app-version.txt")));
        self::assertSame(self::ENV, file_get_contents("{$state['previousDir']}/.env"));
    }

    public function testInstallsTheGivenVersionFromTheCommandLine(): void
    {
        $this->serveRelease('0.23.2');

        self::assertSame(0, Artisan::call(ReleaseInstallCommand::SIGNATURE, ['version' => '0.23.2']));

        self::assertSame('0.23.2', $this->installedVersion());
        self::assertSame(ReleaseInstallState::INSTALLED, ReleaseInstallState::read()['status']);
    }

    public function testListsTheReleasesOnTheCommandLine(): void
    {
        $this->serveRelease('0.23.2');
        $this->serveRelease('0.23.3-rc1');

        self::assertSame(0, Artisan::call(ReleaseInstallCommand::SIGNATURE));

        $output = Artisan::output();
        self::assertStringContainsString("0.23.2 type: 'prod'", $output);
        self::assertStringContainsString("0.23.3-rc1 type: 'prod'", $output);
        self::assertSame('0.23.1', $this->installedVersion());
    }

    public function testDoesNothingWhenNothingIsRequested(): void
    {
        self::assertSame(0, $this->runRequested());
        self::assertNull(ReleaseInstallState::read());
        self::assertSame([], $this->workDirEntries());
    }

    public function testPutsThePreviousCodeBackWhenTheMigrationFails(): void
    {
        $this->serveRelease('0.23.2', ['fail-migrate' => '']);
        $this->requestInstall('0.23.2');

        self::assertSame(1, $this->runRequested());

        self::assertSame('0.23.1', $this->installedVersion());
        $state = ReleaseInstallState::read();
        self::assertSame(ReleaseInstallState::FAILED, $state['status']);
        self::assertStringContainsString('Cannot migrate', $state['error']);
        // The new code is kept, to see what went wrong.
        $entries = $this->workDirEntries();
        self::assertCount(1, $entries);
        self::assertStringStartsWith('failed-memo-0.23.2-', $entries[0]);
    }

    public function testDoesNotSwapWhenTheNewCodeDoesNotStart(): void
    {
        $this->serveRelease('0.23.2', ['fail-migrate:status' => '']);
        $this->requestInstall('0.23.2');

        self::assertSame(1, $this->runRequested());

        self::assertSame('0.23.1', $this->installedVersion());
        self::assertFileDoesNotExist("$this->appDir/artisan.log");
        self::assertStringContainsString('Cannot migrate:status', ReleaseInstallState::read()['error']);
        self::assertSame([], $this->workDirEntries());
    }

    public static function brokenReleases(): array
    {
        return [
            'signed with another key' => [
                ['secretKey' => sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())],
                'not the one signed with the key as version 0.23.2',
            ],
            'signed as another version' => [
                ['signedVersion' => '0.23.3'],
                'not the one signed with the key as version 0.23.2',
            ],
            'another version inside' => [['versionInArchive' => '0.23.3'], 'The archive is of version 0.23.3'],
        ];
    }

    #[DataProvider('brokenReleases')]
    public function testRefusesABrokenRelease(array $release, string $error): void
    {
        $this->serveRelease('0.23.2', ...$release);
        $this->requestInstall('0.23.2');

        self::assertSame(1, $this->runRequested());

        self::assertSame('0.23.1', $this->installedVersion());
        self::assertStringContainsString($error, ReleaseInstallState::read()['error']);
        self::assertSame([], $this->workDirEntries());
    }

    public function testRefusesAMissingArchive(): void
    {
        $this->requestInstall('0.23.2');

        self::assertSame(1, $this->runRequested());

        self::assertSame(ReleaseInstallState::FAILED, ReleaseInstallState::read()['status']);
        self::assertSame([], $this->workDirEntries());
    }

    public function testTellsWhichDirectoryItCannotMake(): void
    {
        $this->serveRelease('0.23.2');
        $this->requestInstall('0.23.2');
        chmod($this->homeDir, 0500);
        try {
            self::assertSame(1, $this->runRequested());
        } finally {
            chmod($this->homeDir, 0700);
        }

        self::assertSame(
            "Cannot make $this->workDir: mkdir(): Permission denied",
            ReleaseInstallState::read()['error'],
        );
        self::assertSame('0.23.1', $this->installedVersion());
    }

    public function testRefusesAVersionThatIsNotNewer(): void
    {
        $this->serveRelease('0.23.1-rc2');
        $installer = $this->app->make(ReleaseInstaller::class);

        try {
            $installer->install(new Release('0.23.1-rc2', self::BASE_URL . 'memo-0.23.1-rc2.zip', ''), fn() => null);
            self::fail('Installed');
        } catch (ApiException $exception) {
            self::assertSame('exception.release.release_not_newer', $exception->errorCode);
        }
        Http::assertNothingSent();
    }

    public function testKeepsOnlyTheCodeItReplaced(): void
    {
        $this->serveRelease('0.23.2');
        $this->serveRelease('0.23.3');

        self::assertSame(0, Artisan::call(ReleaseInstallCommand::SIGNATURE, ['version' => '0.23.2']));
        self::assertSame(0, Artisan::call(ReleaseInstallCommand::SIGNATURE, ['version' => '0.23.3']));

        self::assertSame('0.23.3', $this->installedVersion());
        $entries = $this->workDirEntries();
        self::assertCount(1, $entries);
        self::assertStringStartsWith('previous-0.23.2-', $entries[0]);
    }

    public function testWaitsWhileAnotherOperationRuns(): void
    {
        $this->requestInstall('0.23.2');
        $lock = $this->holdOperationLock();
        try {
            self::assertFalse(ReleaseInstallState::isRequested());
            self::assertSame(0, $this->runRequested());
            self::assertSame(ReleaseInstallState::REQUESTED, ReleaseInstallState::read()['status']);
        } finally {
            fclose($lock);
        }
        self::assertTrue(ReleaseInstallState::isRequested());
    }

    public function testInstallThatStoppedIsToldAsFailed(): void
    {
        ReleaseInstallState::write(['status' => ReleaseInstallState::INSTALLING, 'version' => '0.23.2']);

        $state = ReleaseInstallState::read();

        self::assertSame(ReleaseInstallState::FAILED, $state['status']);
        self::assertSame('The install stopped before it finished', $state['error']);
        self::assertFalse(ReleaseInstallState::isRequested());
    }

    public function testBrokenStateDoesNotStopTheScheduler(): void
    {
        file_put_contents(ReleaseInstallState::path(), '{');

        self::assertFalse(ReleaseInstallState::isRequested());
    }

    public function testListsTheReleasesForTheDeveloper(): void
    {
        $this->actAsDeveloper();
        $this->serveRelease('0.23.2');
        $this->served['list'][] = ['version' => 'not a release'];

        $response = $this->get(self::URL);

        $response->assertOk();
        self::assertSame([
            'type' => 'prod',
            'version' => '0.23.2',
            'url' => self::BASE_URL . 'memo-0.23.2.zip',
        ], $response->json('data.releases.0'));
        self::assertCount(1, $response->json('data.releases'));
        self::assertNull($response->json('data.install'));
        // The working copy is not a build of a tag.
        Http::assertSent(fn($request) => $request->url() === self::BASE_URL . '?after=dev&type=prod');
    }

    public function testRequestsTheInstallForTheDeveloper(): void
    {
        $this->actAsDeveloper();
        $this->serveRelease('0.23.2');

        $response = $this->postJson(self::URL . '/install', ['version' => '0.23.2']);

        $response->assertOk();
        self::assertSame(ReleaseInstallState::REQUESTED, $response->json('data.status'));
        self::assertSame(self::BASE_URL . 'memo-0.23.2.zip', ReleaseInstallState::read()['url']);
        self::assertTrue(ReleaseInstallState::isRequested());
        self::assertSame(ReleaseInstallState::REQUESTED, $this->get(self::URL)->json('data.install.status'));
        // Nothing is installed by the app itself.
        self::assertSame('0.23.1', $this->installedVersion());

        $this->assertError(
            $this->postJson(self::URL . '/install', ['version' => '0.23.2']),
            409,
            'exception.release.release_install_pending',
        );
    }

    public function testRefusesAVersionNotOnTheList(): void
    {
        $this->actAsDeveloper();
        $this->serveRelease('0.23.2');

        $this->assertError(
            $this->postJson(self::URL . '/install', ['version' => '0.23.3']),
            404,
            'exception.release.release_not_available',
        );
        self::assertNull(ReleaseInstallState::read());
    }

    public function testTellsWhenTheListIsUnavailable(): void
    {
        $this->actAsDeveloper();
        $this->serverDown = true;

        $this->assertError($this->get(self::URL), 502, 'exception.release.release_list_unavailable');
    }

    public function testTellsWhenUpdatesAreNotConfigured(): void
    {
        $this->actAsDeveloper();
        Config::set('app.releases_url', null);

        $this->assertError($this->get(self::URL), 409, 'exception.release.releases_disabled');
        $this->assertError(
            $this->postJson(self::URL . '/install', ['version' => '0.23.2']),
            409,
            'exception.release.releases_disabled',
        );
    }

    public function testIsOnlyForDevelopers(): void
    {
        $this->actAsDeveloper(developer: false);

        $this->assertError($this->get(self::URL), 403, 'exception.forbidden');
        $this->assertError(
            $this->postJson(self::URL . '/install', ['version' => '0.23.2']),
            403,
            'exception.forbidden',
        );
    }
}
