<?php

namespace App\Services\Release;

use App\Exceptions\ExceptionFactory;
use App\Exceptions\FatalExceptionFactory;
use App\Services\Database\DatabaseDumpHelper;
use App\Services\Database\DatabaseOperationLock;
use App\Utils\Date\DateHelper;
use DateTimeImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The install of a release asked for in the app, and how it went, kept in a file next to the dumps, where both the app
 * and the commands can write. The app only asks for the install, as it cannot write next to its own code, and should
 * not replace the code it runs from. The scheduler then starts ReleaseInstallCommand, which installs it.
 *
 * One install at a time: there is one file, and the install holds the lock of the operations.
 */
final class ReleaseInstallState
{
    public const string REQUESTED = 'requested';
    public const string INSTALLING = 'installing';
    public const string INSTALLED = 'installed';
    public const string FAILED = 'failed';

    public static function path(): string
    {
        return DatabaseDumpHelper::getDatabaseDumpsPath() . '/release-install.json';
    }

    /**
     * An install that is installing, while nothing holds the lock of the operations, was stopped, e.g. killed,
     * so it is told as failed.
     *
     * @return ?array<string, mixed> null when nothing was ever asked for
     */
    public static function read(): ?array
    {
        $path = self::path();
        if (!file_exists($path)) {
            return null;
        }
        $state = json_decode((string)file_get_contents($path), associative: true);
        if (!is_array($state)) {
            Log::error("Invalid state of the release install '$path'");
            FatalExceptionFactory::unexpected()->throw();
        }
        if (($state['status'] ?? null) === self::INSTALLING && !DatabaseOperationLock::isHeldElsewhere()) {
            $state['status'] = self::FAILED;
            $state['error'] ??= 'The install stopped before it finished';
        }
        return $state;
    }

    /** @param array<string, mixed> $state */
    public static function write(array $state): void
    {
        $path = self::path();
        $temporaryPath = "$path.tmp";
        // Not readable by others, as the dumps next to it.
        $umask = umask(0077);
        try {
            // Through a temporary file, so that the app never reads it half written.
            $json = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $written = (file_put_contents($temporaryPath, $json) !== false) && rename($temporaryPath, $path);
        } finally {
            umask($umask);
        }
        if (!$written) {
            Log::error("Cannot write the state of the release install '$path'");
            FatalExceptionFactory::unexpected()->throw();
        }
    }

    /** @return array<string, mixed> the new state */
    public static function request(Release $release, ?string $userId): array
    {
        if (in_array(self::read()['status'] ?? null, [self::REQUESTED, self::INSTALLING], strict: true)) {
            ExceptionFactory::releaseInstallPending()->throw();
        }
        $state = [
            'status' => self::REQUESTED,
            'version' => $release->version,
            'url' => $release->url,
            'signatureUrl' => $release->signatureUrl,
            'requestedAt' => self::now(),
            'requestedBy' => $userId,
        ];
        self::write($state);
        return $state;
    }

    /** @param array<string, mixed> $state */
    public static function releaseOf(array $state): Release
    {
        return new Release($state['version'], $state['url'], $state['signatureUrl']);
    }

    /**
     * Whether the scheduler is to start the install. It never fails, as a failure would stop the scheduler, also
     * from starting the nightly dump.
     */
    public static function isRequested(): bool
    {
        try {
            return DatabaseDumpHelper::dumpsEnabled()
                && (self::read()['status'] ?? null) === self::REQUESTED
                && !DatabaseOperationLock::isHeldElsewhere();
        } catch (Throwable $exception) {
            report($exception);
            return false;
        }
    }

    public static function now(): string
    {
        return DateHelper::toZuluString(new DateTimeImmutable());
    }
}
