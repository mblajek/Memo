<?php

/** @noinspection PhpUnused */

namespace App\Console\Commands;

use App\Services\Database\DatabaseDumpHelper;
use App\Services\Database\DatabaseOperationLock;
use App\Services\Release\Release;
use App\Services\Release\ReleaseInstaller;
use App\Services\Release\ReleaseInstallState;
use App\Services\Release\ReleaseList;
use App\Utils\AppVersion;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Lists the releases this server can be updated to, or installs one (see ReleaseInstaller), either the one given,
 * or the one asked for in the app, which the scheduler starts it for (see routes/console.php).
 *
 * The install holds the lock of the operations, so that no dump or restore runs during it.
 */
class ReleaseInstallCommand extends Command
{
    public const string SIGNATURE = 'fz:release-install';

    protected $signature = self::SIGNATURE
    . ' {version? : The version to install now, from the list of releases}'
    . ' {--requested : Install the version asked for in the app, if any}';
    protected $description = 'List the releases the app can be updated to, or install one';

    public function handle(): int
    {
        $version = $this->argument('version');
        $requested = (bool)$this->option('requested');
        if ($version === null && !$requested) {
            $this->list();
            return self::SUCCESS;
        }

        DatabaseDumpHelper::checkDumpsEnabled();
        return DatabaseOperationLock::hold(
            function () use ($version, $requested): int {
                if ($requested) {
                    $state = ReleaseInstallState::read();
                    // Already taken by another process, which held the lock.
                    if (($state['status'] ?? null) !== ReleaseInstallState::REQUESTED) {
                        return self::SUCCESS;
                    }
                    return $this->install(ReleaseInstallState::releaseOf($state), $state);
                }
                $release = ReleaseList::find($version);
                if ($release === null) {
                    $this->error("Version $version is not on the list of releases");
                    return self::FAILURE;
                }
                return $this->install($release, ['version' => $release->version]);
            },
            // Whatever holds the lock is running, and the scheduler starts the install again in a minute.
            whenBusy: $requested ? fn(): int => self::SUCCESS : null,
        );
    }

    private function list(): void
    {
        $this->line('Installed: ' . AppVersion::get());
        $releases = ReleaseList::fetch();
        if (!$releases) {
            $this->line('No releases to install');
        }
        foreach ($releases as $release) {
            $details = array_map(fn(mixed $value): string => var_export($value, true), $release->details);
            $this->line("$release->version " . implode(', ', array_map(
                fn(string $key, string $value): string => "$key: $value",
                array_keys($details),
                $details,
            )));
        }
    }

    /** @param array<string, mixed> $state */
    private function install(Release $release, array $state): int
    {
        $state = [
            ...$state,
            'status' => ReleaseInstallState::INSTALLING,
            'fromVersion' => AppVersion::tag() ?? AppVersion::DEV,
            'startedAt' => ReleaseInstallState::now(),
        ];
        ReleaseInstallState::write($state);
        Log::info("Installing release $release->version over " . $state['fromVersion']);
        try {
            // In the try, so that an install asked for in the app, but not configured, is not retried forever.
            $installer = App::make(ReleaseInstaller::class);
            $previousDir = $installer->install($release, function (string $step) use (&$state, $release): void {
                $this->line($step);
                Log::info("Release $release->version: $step");
                $state['step'] = $step;
                ReleaseInstallState::write($state);
            });
        } catch (Throwable $exception) {
            ReleaseInstallState::write([
                ...$state,
                'status' => ReleaseInstallState::FAILED,
                'error' => $exception->getMessage(),
                'finishedAt' => ReleaseInstallState::now(),
            ]);
            $this->error("Release $release->version not installed: {$exception->getMessage()}");
            report($exception);
            return self::FAILURE;
        }
        ReleaseInstallState::write([
            ...$state,
            'status' => ReleaseInstallState::INSTALLED,
            'previousDir' => $previousDir,
            'finishedAt' => ReleaseInstallState::now(),
        ]);
        Log::info("Release $release->version installed");
        $this->info("Release $release->version installed");
        return self::SUCCESS;
    }
}
