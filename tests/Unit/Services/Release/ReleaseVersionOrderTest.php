<?php

namespace Tests\Unit\Services\Release;

use App\Exceptions\ApiException;
use App\Services\Release\ReleaseInstaller;
use PHPUnit\Framework\TestCase;

/** A test build ("-devN") comes before the release it leads to, so a test server can take each next one. */
class ReleaseVersionOrderTest extends TestCase
{
    private const array IN_ORDER = [
        '1.2.3-dev2',
        '1.2.3-dev10',
        '1.2.3-rc5-dev5',
        '1.2.3-rc5-dev6',
        '1.2.3-rc5-dev10',
        '1.2.3-rc5',
        '1.2.3-rc6-dev1',
        '1.2.3-rc6',
        '1.2.3',
        '1.2.4-dev1',
        '1.2.4-rc1-dev1',
        '1.2.4-rc1',
    ];

    private function isNewer(string $version, ?string $installed): bool
    {
        try {
            ReleaseInstaller::checkNewer($version, $installed);
            return true;
        } catch (ApiException) {
            return false;
        }
    }

    public function testTakesOnlyALaterVersion(): void
    {
        foreach (self::IN_ORDER as $installedIndex => $installed) {
            foreach (self::IN_ORDER as $index => $version) {
                self::assertSame(
                    $index > $installedIndex,
                    $this->isNewer($version, $installed),
                    "$version over $installed",
                );
            }
        }
    }

    public function testBuildNotOfATagTakesAny(): void
    {
        foreach (self::IN_ORDER as $version) {
            self::assertTrue($this->isNewer($version, null), $version);
        }
    }
}
