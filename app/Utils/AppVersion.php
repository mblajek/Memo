<?php

namespace App\Utils;

use Illuminate\Support\Facades\App;

/**
 * The version of the running build: "1.2.3", "1.2.3 RC4", or "dev".
 *
 * scripts/build_release.php writes the version of the tag it builds ("1.2.3", "1.2.3-rc4") to the file,
 * or "dev" when it builds without a tag. A working copy that was never built has no file, so it is "dev" too.
 */
final class AppVersion
{
    public const string FILE = 'app/app-version.txt';
    public const string DEV = 'dev';

    private static ?string $version = null;

    public static function get(): string
    {
        return self::$version ??= self::fromTagVersion(self::readFile()) ?? self::DEV;
    }

    /** "1.2.3" → "1.2.3", "1.2.3-rc4" → "1.2.3 RC4", anything else → null. */
    public static function fromTagVersion(?string $tagVersion): ?string
    {
        if ($tagVersion === null || !preg_match('/^(\d+\.\d+\.\d+)(?:-rc(\d+))?$/', $tagVersion, $match)) {
            return null;
        }
        return isset($match[2]) ? "{$match[1]} RC{$match[2]}" : $match[1];
    }

    private static function readFile(): ?string
    {
        $path = App::storagePath(self::FILE);
        $content = is_file($path) ? file_get_contents($path) : false;
        return is_string($content) ? trim($content) : null;
    }
}
