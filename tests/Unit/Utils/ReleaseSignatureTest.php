<?php

namespace Tests\Unit\Utils;

use App\Utils\ReleaseSignature;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ReleaseSignatureTest extends TestCase
{
    private string $archive;
    private string $secretKey;
    private string $publicKey;

    protected function setUp(): void
    {
        $this->archive = tempnam(sys_get_temp_dir(), 'release_signature_test_');
        file_put_contents($this->archive, 'the archive');
        $keyPair = sodium_crypto_sign_keypair();
        $this->secretKey = sodium_crypto_sign_secretkey($keyPair);
        $this->publicKey = ReleaseSignature::publicKeyOf($this->secretKey);
    }

    protected function tearDown(): void
    {
        unlink($this->archive);
    }

    private function assertRejected(
        string $version,
        string $signature,
        string $message,
        ?string $publicKey = null,
    ): void {
        try {
            ReleaseSignature::verify($this->archive, $version, $signature, $publicKey ?? $this->publicKey);
            self::fail('Not rejected');
        } catch (RuntimeException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    public function testVerifiesItsSignature(): void
    {
        foreach (['0.23.1', '0.23.1-rc2', '0.23.1-dev3', '0.23.1-rc2-dev10'] as $version) {
            $signature = ReleaseSignature::sign($this->archive, $version, $this->secretKey);
            ReleaseSignature::verify($this->archive, $version, $signature, $this->publicKey);
        }
        $this->addToAssertionCount(4);
    }

    public function testSignatureIsShortEnoughForTheList(): void
    {
        self::assertSame(88, strlen(ReleaseSignature::sign($this->archive, '0.23.1', $this->secretKey)));
    }

    public function testRejectsAnotherArchive(): void
    {
        $signature = ReleaseSignature::sign($this->archive, '0.23.1', $this->secretKey);
        file_put_contents($this->archive, 'another archive');
        $this->assertRejected('0.23.1', $signature, 'not the one signed with the key as version 0.23.1');
    }

    public function testRejectsAnotherVersion(): void
    {
        $signature = ReleaseSignature::sign($this->archive, '0.23.1-rc2', $this->secretKey);
        $this->assertRejected('0.23.1', $signature, 'not the one signed with the key');
    }

    public function testRejectsAnotherKey(): void
    {
        $signature = ReleaseSignature::sign($this->archive, '0.23.1', $this->secretKey);
        $otherKey = ReleaseSignature::publicKeyOf(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()));
        $this->assertRejected('0.23.1', $signature, 'not the one signed with the key', $otherKey);
    }

    public function testRejectsWithoutPublicKey(): void
    {
        $signature = ReleaseSignature::sign($this->archive, '0.23.1', $this->secretKey);
        $this->assertRejected('0.23.1', $signature, 'no public key', '');
    }

    public function testRejectsInvalidSignature(): void
    {
        $this->assertRejected('0.23.1', '', 'Invalid signature');
        $this->assertRejected('0.23.1', 'not base64!', 'Invalid signature');
        $this->assertRejected('0.23.1', base64_encode(str_repeat('x', 63)), 'Invalid signature');
    }

    public function testRejectsInvalidVersion(): void
    {
        $signature = ReleaseSignature::sign($this->archive, '0.23.1', $this->secretKey);
        $this->assertRejected('v0.23.1', $signature, 'Invalid release version');
    }

    public function testSignsOnlyReleaseVersions(): void
    {
        foreach (['dev', 'v0.23.1', '0.23', '0.23.x'] as $version) {
            try {
                ReleaseSignature::sign($this->archive, $version, $this->secretKey);
                self::fail("Signed version $version");
            } catch (RuntimeException $e) {
                self::assertStringContainsString('Invalid release version', $e->getMessage());
            }
        }
    }

    public function testReadsSecretKeyFile(): void
    {
        $keyFile = tempnam(sys_get_temp_dir(), 'release_key_test_');
        try {
            file_put_contents($keyFile, base64_encode($this->secretKey) . "\n");
            self::assertSame($this->secretKey, ReleaseSignature::readSecretKey($keyFile));
            file_put_contents($keyFile, base64_encode('too short'));
            $this->expectException(RuntimeException::class);
            ReleaseSignature::readSecretKey($keyFile);
        } finally {
            unlink($keyFile);
        }
    }
}
