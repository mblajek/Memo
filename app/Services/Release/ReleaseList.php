<?php

namespace App\Services\Release;

use App\Exceptions\ExceptionFactory;
use App\Utils\AppVersion;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * The releases this server can be updated to, from the address in APP_RELEASES_URL. The address says which releases
 * the server is interested in, e.g. only the final ones, newer than the installed version, which takes the place of
 * {{v}}, as in "https://example.com/memo-release/?after={{v}}&type=prod". The list is a JSON array of objects with
 * "version", "url", the address of the archive, and "signature", as scripts/build_release.php prints them, and
 * possibly other fields, shown as they are.
 *
 * Nothing on the list is trusted: the archive is installed only when its signature is right (see ReleaseInstaller).
 */
final class ReleaseList
{
    public const string VERSION_PLACEHOLDER = '{{v}}';

    private const int TIMEOUT_SECONDS = 15;

    public static function isEnabled(): bool
    {
        return is_string($url = Config::get('app.releases_url')) && $url !== '';
    }

    public static function url(): string
    {
        if (!self::isEnabled()) {
            ExceptionFactory::releasesDisabled()->throw();
        }
        return str_replace(
            self::VERSION_PLACEHOLDER,
            rawurlencode(AppVersion::tag() ?? AppVersion::DEV),
            Config::string('app.releases_url'),
        );
    }

    /** @return list<Release> */
    public static function fetch(): array
    {
        $url = self::url();
        try {
            $entries = Http::timeout(self::TIMEOUT_SECONDS)->acceptJson()->get($url)->throw()->json();
        } catch (HttpClientException $exception) {
            Log::warning("Cannot get the list of releases from '$url': {$exception->getMessage()}");
            ExceptionFactory::releaseListUnavailable()->throw();
        }
        if (!is_array($entries) || !array_is_list($entries)) {
            Log::warning("The list of releases from '$url' is not a JSON array");
            ExceptionFactory::releaseListUnavailable()->throw();
        }
        $releases = [];
        foreach ($entries as $index => $entry) {
            $release = Release::fromEntry($entry, $url);
            if ($release === null) {
                // One broken entry does not hide the others.
                Log::warning("Entry $index of the list of releases from '$url' is not a release");
                continue;
            }
            $releases[] = $release;
        }
        return $releases;
    }

    public static function find(string $version): ?Release
    {
        foreach (self::fetch() as $release) {
            if ($release->version === $version) {
                return $release;
            }
        }
        return null;
    }
}
