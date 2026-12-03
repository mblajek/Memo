<?php

namespace Tests\Unit\Utils;

use App\Utils\AppVersion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AppVersionTest extends TestCase
{
    public static function tagVersions(): array
    {
        return [
            'final' => ['0.23.1', '0.23.1'],
            'rc' => ['0.23.1-rc2', '0.23.1 RC2'],
            'multi-digit' => ['10.123.45-rc12', '10.123.45 RC12'],
            'test build' => ['0.23.1-dev5', '0.23.1 DEV5'],
            'test build of rc' => ['0.23.1-rc2-dev12', '0.23.1 RC2 DEV12'],
            'dev before rc' => ['0.23.1-dev5-rc2', null],
            'dev without number' => ['0.23.1-dev', null],
            'dev' => ['dev', null],
            'empty' => ['', null],
            'missing file' => [null, null],
            'with v' => ['v0.23.1', null],
            'two parts' => ['0.23', null],
            'x' => ['0.23.x', null],
            'other suffix' => ['0.23.1-beta1', null],
            'rc without number' => ['0.23.1-rc', null],
        ];
    }

    #[DataProvider('tagVersions')]
    public function testFromTagVersion(?string $tagVersion, ?string $expected): void
    {
        self::assertSame($expected, AppVersion::fromTagVersion($tagVersion));
    }
}
