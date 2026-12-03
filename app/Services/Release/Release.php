<?php

namespace App\Services\Release;

use App\Utils\AppVersion;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use InvalidArgumentException;
use Psr\Http\Message\UriInterface;

/**
 * A release on the list of ReleaseList: its version, where its archive is, the signature of the archive (see
 * App\Utils\ReleaseSignature), and whatever else the list says about it, shown as it is.
 */
final readonly class Release
{
    /** @param array<string, scalar|null> $details */
    public function __construct(
        public string $version,
        public string $url,
        public string $signature,
        public array $details = [],
    ) {
    }

    /**
     * An entry of the list, with the address of its archive resolved against the address of the list, so that it can
     * be relative to it, e.g. just the name of the file. The signature is not checked here: only the archive it
     * signs can tell whether it is right.
     *
     * @return ?self null for an entry that is not a release
     */
    public static function fromEntry(mixed $entry, string $listUrl): ?self
    {
        if (!is_array($entry)) {
            return null;
        }
        $version = $entry['version'] ?? null;
        $url = $entry['url'] ?? null;
        $signature = $entry['signature'] ?? null;
        if (
            !is_string($version) || !AppVersion::isTagVersion($version) || !is_string($url) || $url === ''
            || !is_string($signature) || $signature === ''
        ) {
            return null;
        }
        $uri = self::resolve($listUrl, $url);
        if ($uri === null) {
            return null;
        }
        $details = array_filter(
            $entry,
            fn(mixed $value, int|string $key) => is_string($key) && (is_scalar($value) || $value === null)
                && !in_array($key, ['version', 'url', 'signature'], strict: true),
            ARRAY_FILTER_USE_BOTH,
        );
        return new self($version, (string)$uri, $signature, $details);
    }

    /** @return ?UriInterface null when the address is not one of http or https */
    private static function resolve(string $base, string $relative): ?UriInterface
    {
        try {
            $uri = UriResolver::resolve(new Uri($base), new Uri($relative));
        } catch (InvalidArgumentException) {
            return null;
        }
        return (in_array($uri->getScheme(), ['http', 'https'], strict: true) && $uri->getHost() !== '') ? $uri : null;
    }

    /** @return array<string, scalar|null> what the app shows, without the signature, which tells nobody anything */
    public function toArray(): array
    {
        return [
            ...$this->details,
            'version' => $this->version,
            'url' => $this->url,
        ];
    }
}
