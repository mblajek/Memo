<?php

namespace App\Services\Release;

use App\Utils\AppVersion;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use InvalidArgumentException;
use Psr\Http\Message\UriInterface;

/**
 * A release on the list of ReleaseList: its version, where its archive and the signature of the archive are, and
 * whatever else the list says about it, shown as it is.
 */
final readonly class Release
{
    /** @param array<string, scalar|null> $details */
    public function __construct(
        public string $version,
        public string $url,
        public string $signatureUrl,
        public array $details = [],
    ) {
    }

    /**
     * An entry of the list, with its addresses resolved against the address of the list, so that they can be
     * relative to it. The signature is next to the archive, with ".sig" added, unless the entry says otherwise.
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
        $signatureUrl = $entry['signatureUrl'] ?? null;
        if (
            !is_string($version) || !AppVersion::isTagVersion($version) || !is_string($url) || $url === ''
            || ($signatureUrl !== null && (!is_string($signatureUrl) || $signatureUrl === ''))
        ) {
            return null;
        }
        $zipUri = self::resolve($listUrl, $url);
        $signatureUri = ($signatureUrl === null)
            ? $zipUri?->withPath($zipUri->getPath() . '.sig') : self::resolve($listUrl, $signatureUrl);
        if ($zipUri === null || $signatureUri === null) {
            return null;
        }
        $details = array_filter(
            $entry,
            fn(mixed $value, int|string $key) => is_string($key) && (is_scalar($value) || $value === null)
                && !in_array($key, ['version', 'url', 'signatureUrl'], strict: true),
            ARRAY_FILTER_USE_BOTH,
        );
        return new self($version, (string)$zipUri, (string)$signatureUri, $details);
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

    /** @return array<string, scalar|null> */
    public function toArray(): array
    {
        return [
            ...$this->details,
            'version' => $this->version,
            'url' => $this->url,
            'signatureUrl' => $this->signatureUrl,
        ];
    }
}
