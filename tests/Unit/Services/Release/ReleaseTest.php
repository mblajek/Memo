<?php

namespace Tests\Unit\Services\Release;

use App\Services\Release\Release;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ReleaseTest extends TestCase
{
    private const string LIST_URL = 'https://example.com/memo-release/?after=0.23.1&type=prod';

    public static function urls(): array
    {
        return [
            'relative' => ['memo-0.23.2.zip', 'https://example.com/memo-release/memo-0.23.2.zip'],
            'relative in a directory' => ['zip/memo.zip', 'https://example.com/memo-release/zip/memo.zip'],
            'from the root' => ['/files/memo.zip', 'https://example.com/files/memo.zip'],
            'absolute' => ['https://cdn.example.org/memo.zip', 'https://cdn.example.org/memo.zip'],
            'other scheme' => ['ftp://example.com/memo.zip', null],
            'file' => ['file:///etc/passwd', null],
            'empty' => ['', null],
            'not a string' => [123, null],
        ];
    }

    #[DataProvider('urls')]
    public function testResolvesTheUrlAgainstTheList(mixed $url, ?string $expected): void
    {
        $release = Release::fromEntry(['version' => '0.23.2', 'url' => $url], self::LIST_URL);
        self::assertSame($expected, $release?->url);
    }

    public function testSignatureIsNextToTheArchiveByDefault(): void
    {
        $release = Release::fromEntry(['version' => '0.23.2', 'url' => 'get.php?file=memo.zip'], self::LIST_URL);
        self::assertSame('https://example.com/memo-release/get.php.sig?file=memo.zip', $release?->signatureUrl);
    }

    public function testSignatureCanBeElsewhere(): void
    {
        $release = Release::fromEntry(
            ['version' => '0.23.2', 'url' => 'memo.zip', 'signatureUrl' => 'sig/memo.json'],
            self::LIST_URL,
        );
        self::assertSame('https://example.com/memo-release/sig/memo.json', $release?->signatureUrl);
    }

    public static function notReleases(): array
    {
        return [
            'not an object' => ['0.23.2'],
            'no version' => [['url' => 'memo.zip']],
            'version with v' => [['version' => 'v0.23.2', 'url' => 'memo.zip']],
            'version of dev' => [['version' => 'dev', 'url' => 'memo.zip']],
            'no url' => [['version' => '0.23.2']],
            'signature not a string' => [['version' => '0.23.2', 'url' => 'memo.zip', 'signatureUrl' => 1]],
            'signature of another scheme' => [
                ['version' => '0.23.2', 'url' => 'memo.zip', 'signatureUrl' => 'ftp://example.com/memo.zip.sig'],
            ],
        ];
    }

    #[DataProvider('notReleases')]
    public function testSkipsWhatIsNotARelease(mixed $entry): void
    {
        self::assertNull(Release::fromEntry($entry, self::LIST_URL));
    }

    public function testKeepsTheOtherScalarFieldsAsDetails(): void
    {
        $release = Release::fromEntry([
            'version' => '0.23.2-rc1',
            'url' => 'memo.zip',
            'type' => 'rc',
            'date' => '2026-11-30T22:12:57Z',
            'size' => 123,
            'notes' => null,
            'nested' => ['a' => 1],
            5 => 'by index',
        ], self::LIST_URL);

        self::assertSame([
            'type' => 'rc',
            'date' => '2026-11-30T22:12:57Z',
            'size' => 123,
            'notes' => null,
            'version' => '0.23.2-rc1',
            'url' => 'https://example.com/memo-release/memo.zip',
            'signatureUrl' => 'https://example.com/memo-release/memo.zip.sig',
        ], $release?->toArray());
    }
}
