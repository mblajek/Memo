<?php

namespace App\Services\Release;

use App\Exceptions\ExceptionFactory;
use App\Utils\AppVersion;
use App\Utils\ReleaseSignature;
use Closure;
use ErrorException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Installs a release from its signed archive: downloads it, checks its signature, unpacks it next to the installed
 * code, gives it the .env of the installed code, checks that it starts, swaps the directories and migrates. When the
 * migration fails, the previous code is put back, and the database stays as the migrations left it. No dump is made,
 * and the app is not put into maintenance.
 *
 * The signature is checked by the code already installed, with the key of its configuration, never by the code of
 * the archive, which is not yet known to be genuine.
 *
 * The installed code is in appDir, e.g. ~/memo, and the rest in workDir, e.g. ~/memo-releases: the archive while
 * it is installed, and the previous code, for a manual rollback, until the next install. The swap is two renames
 * within one file system, so the paths of the code stay the same, e.g. for open_basedir and DocumentRoot.
 *
 * It runs in a command, never in the app, which cannot write next to its code (open_basedir). After the swap,
 * the code of the process is no longer where it was loaded from, so from then on it does nothing that needs more of
 * its classes: the migration runs in a process of the new code.
 */
final readonly class ReleaseInstaller
{
    private const int CONNECT_TIMEOUT_SECONDS = 15;
    private const int DOWNLOAD_TIMEOUT_SECONDS = 600;
    private const int OUTPUT_LOG_LENGTH = 10_000;

    private Filesystem $files;

    public function __construct(
        private string $appDir,
        private string $workDir,
        private string $publicKey,
    ) {
        $this->files = new Filesystem();
    }

    public static function make(): self
    {
        self::checkEnabled();
        $appDir = App::basePath();
        return new self($appDir, dirname($appDir) . '/memo-releases', Config::string('app.release_public_key'));
    }

    public static function checkEnabled(): void
    {
        $publicKey = Config::get('app.release_public_key');
        if (!ReleaseList::isEnabled() || !is_string($publicKey) || $publicKey === '') {
            ExceptionFactory::releasesDisabled()->throw();
        }
    }

    /**
     * Refuses a version that is not newer than the installed one, so that an older release, even a genuine one,
     * is not installed by mistake. A build that is not of a tag takes any.
     */
    public static function checkNewer(string $version, ?string $installed): void
    {
        if ($installed !== null && version_compare($version, $installed, '<=')) {
            ExceptionFactory::releaseNotNewer($version, $installed)->throw();
        }
    }

    /**
     * @param Closure(string): void $log told what is done, before it is done
     * @return string the directory with the previous code
     */
    public function install(Release $release, Closure $log): string
    {
        $installed = AppVersion::readTag("$this->appDir/storage/" . AppVersion::FILE);
        self::checkNewer($release->version, $installed);

        $this->makeDir($this->workDir);
        $name = "memo-$release->version";
        $archive = "$this->workDir/$name.zip";
        $unpackDir = "$this->workDir/unpack-$name";
        $previousDir = "$this->workDir/previous-" . ($installed ?? AppVersion::DEV) . '-' . date('Ymd-His');

        try {
            $log("Downloading $release->url");
            Http::connectTimeout(self::CONNECT_TIMEOUT_SECONDS)->timeout(self::DOWNLOAD_TIMEOUT_SECONDS)
                ->sink($archive)->get($release->url)->throw();

            $log('Checking the signature');
            ReleaseSignature::verify($archive, $release->version, $release->signature, $this->publicKey);

            $log('Unpacking');
            $newDir = $this->unpack($archive, $unpackDir, $release->version);

            $log('Checking that the new code starts');
            $this->artisan($newDir, ['migrate:status']);

            $log("Swapping the code, the previous one to $previousDir");
            $this->rename($this->appDir, $previousDir);
            try {
                $this->rename($newDir, $this->appDir);
            } catch (Throwable $exception) {
                $this->rename($previousDir, $this->appDir);
                throw $exception;
            }

            $log('Migrating');
            try {
                $output = $this->artisan($this->appDir, ['migrate', '--force']);
            } catch (Throwable $exception) {
                $failedDir = "$this->workDir/failed-$name-" . date('Ymd-His');
                $log("Putting the previous code back, the new one to $failedDir");
                $this->rename($this->appDir, $failedDir);
                $this->rename($previousDir, $this->appDir);
                throw $exception;
            }
            $log('Migrated: ' . trim($output));
        } finally {
            if (is_file($archive)) {
                unlink($archive);
            }
            $this->files->deleteDirectory($unpackDir);
        }

        // Only the code just replaced is kept, as each takes space.
        foreach ([...glob("$this->workDir/previous-*") ?: [], ...glob("$this->workDir/failed-*") ?: []] as $dir) {
            if ($dir !== $previousDir) {
                $this->files->deleteDirectory($dir);
            }
        }
        return $previousDir;
    }

    /** @return string the directory of the new code */
    private function unpack(string $archive, string $unpackDir, string $version): string
    {
        // Left by an install that failed.
        $this->files->deleteDirectory($unpackDir);
        $this->makeDir($unpackDir);
        $zip = new ZipArchive();
        if ($zip->open($archive, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException("Cannot open the archive $archive");
        }
        try {
            if (!$zip->extractTo($unpackDir)) {
                throw new RuntimeException("Cannot unpack the archive $archive");
            }
        } finally {
            $zip->close();
        }

        $entries = array_values(array_diff(scandir($unpackDir) ?: [], ['.', '..']));
        $newDir = "$unpackDir/" . ($entries[0] ?? '');
        if (count($entries) !== 1 || !is_dir($newDir) || !is_file("$newDir/artisan")) {
            throw new RuntimeException('The archive is not a directory of the app');
        }
        $tag = AppVersion::readTag("$newDir/storage/" . AppVersion::FILE);
        if ($tag !== $version) {
            throw new RuntimeException('The archive is of version ' . ($tag ?? AppVersion::DEV) . ", not $version");
        }

        // The configuration of the server, the only thing of the installed code that is not in a release.
        $envPath = "$this->appDir/.env";
        if (is_file($envPath)) {
            if (!copy($envPath, "$newDir/.env") || !chmod("$newDir/.env", fileperms($envPath) & 07777)) {
                throw new RuntimeException("Cannot copy $envPath");
            }
        }
        // The web server reads it, so it gets the permissions of the installed code, and not the ones of this process.
        if (!chmod($newDir, fileperms($this->appDir) & 07777)) {
            throw new RuntimeException("Cannot change the permissions of $newDir");
        }
        return $newDir;
    }

    /**
     * Runs artisan of the code in the directory in its own process.
     *
     * @param list<string> $arguments
     * @return string the output
     */
    private function artisan(string $dir, array $arguments): string
    {
        $process = proc_open(
            command: [PHP_BINARY, "$dir/artisan", ...$arguments, '--no-interaction'],
            descriptor_spec: [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            pipes: $pipes,
            cwd: $dir,
        );
        $command = 'artisan ' . implode(' ', $arguments);
        if ($process === false) {
            throw new RuntimeException("Cannot start $command");
        }
        $output = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $code = proc_close($process);
        if ($code !== 0) {
            throw new RuntimeException(
                "$command of $dir ended with code $code: " . substr(trim($output), -self::OUTPUT_LOG_LENGTH),
            );
        }
        return $output;
    }

    private function makeDir(string $dir): void
    {
        // It gets the previous code, with its .env.
        if (!is_dir($dir)) {
            $this->fileOperation("Cannot make $dir", fn() => mkdir($dir, 0700, recursive: true));
        }
    }

    private function rename(string $from, string $to): void
    {
        $this->fileOperation("Cannot move $from to $to", fn() => rename($from, $to));
    }

    /**
     * The warning of a failed file function, which Laravel turns into an exception, tells only the reason, e.g.
     * "Permission denied", so the paths are added to it.
     *
     * @param Closure(): bool $operation
     */
    private function fileOperation(string $error, Closure $operation): void
    {
        try {
            $done = $operation();
        } catch (ErrorException $exception) {
            throw new RuntimeException("$error: {$exception->getMessage()}", previous: $exception);
        }
        if (!$done) {
            throw new RuntimeException($error);
        }
    }
}
