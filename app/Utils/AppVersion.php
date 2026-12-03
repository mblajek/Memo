<?php

namespace App\Utils;

use Illuminate\Support\Facades\App;

/**
 * The version of the running build: "1.2.3", "1.2.3 RC4", "1.2.3 RC4 DEV5", or "dev".
 *
 * scripts/build_release.php writes the version it builds ("1.2.3", "1.2.3-rc4", or of a test build "1.2.3-dev5",
 * "1.2.3-rc4-dev5") to the file, and nothing when it builds without a version, which is "dev". A working copy that
 * was never built has no file, so it is "dev" too.
 */
final class AppVersion
{
    /** In the storage directory of the build. */
    public const string FILE = 'app/app-version.txt';
    public const string DEV = 'dev';

    private const string TAG_PATTERN = '/^(\d+\.\d+\.\d+)(?:-rc(\d+))?(?:-dev(\d+))?$/';

    private static ?string $version = null;

    public static function get(): string
    {
        return self::$version ??= self::fromTagVersion(self::tag()) ?? self::DEV;
    }

    /** The version of the tag the running build was made from, "1.2.3" or "1.2.3-rc4", or null for "dev". */
    public static function tag(): ?string
    {
        return self::readTag(App::storagePath(self::FILE));
    }

    /** The version of the tag in the version file of a build, also one that is not running, or null for "dev". */
    public static function readTag(string $path): ?string
    {
        $content = is_file($path) ? file_get_contents($path) : false;
        $tag = is_string($content) ? trim($content) : null;
        return self::isTagVersion($tag) ? $tag : null;
    }

    public static function isTagVersion(?string $tagVersion): bool
    {
        return $tagVersion !== null && preg_match(self::TAG_PATTERN, $tagVersion) === 1;
    }

    /** "1.2.3" → "1.2.3", "1.2.3-rc4" → "1.2.3 RC4", "1.2.3-rc4-dev5" → "1.2.3 RC4 DEV5", anything else → null. */
    public static function fromTagVersion(?string $tagVersion): ?string
    {
        if ($tagVersion === null || !preg_match(self::TAG_PATTERN, $tagVersion, $match)) {
            return null;
        }
        return $match[1]
            . ((($match[2] ?? '') !== '') ? " RC{$match[2]}" : '')
            . ((($match[3] ?? '') !== '') ? " DEV{$match[3]}" : '');
    }
}
