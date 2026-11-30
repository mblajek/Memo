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

    private function assertRejected(string $signature, string $message, ?string $publicKey = null): void
    {
        try {
            ReleaseSignature::verify($this->archive, $signature, $publicKey ?? $this->publicKey);
            self::fail('Not rejected');
        } catch (RuntimeException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    public function testVerifiesItsSignature(): void
    {
        foreach (['0.23.1', '0.23.1-rc2'] as $version) {
            $signature = ReleaseSignature::sign($this->archive, $version, $this->secretKey);
            self::assertSame($version, ReleaseSignature::verify($this->archive, $signature, $this->publicKey));
        }
    }

    public function testRejectsAnotherArchive(): void
    {
        $signature = ReleaseSignature::sign($this->archive, '0.23.1', $this->secretKey);
        file_put_contents($this->archive, 'another archive');
        $this->assertRejected($signature, 'not the signed one');
    }

    public function testRejectsAnotherVersion(): void
    {
        $signature = ReleaseSignature::sign($this->archive, '0.23.1-rc2', $this->secretKey);
        $this->assertRejected(str_replace('"0.23.1-rc2"', '"0.23.1"', $signature), 'not one made with the key');
    }

    public function testRejectsAnotherHash(): void
    {
        file_put_contents($this->archive, 'another archive');
        $otherHash = hash_file('sha512', $this->archive);
        file_put_contents($this->archive, 'the archive');
        $signature = ReleaseSignature::sign($this->archive, '0.23.1', $this->secretKey);
        $data = json_decode($signature, true);
        $data['sha512'] = $otherHash;
        $this->assertRejected(json_encode($data), 'not one made with the key');
    }

    public function testRejectsAnotherKey(): void
    {
        $signature = ReleaseSignature::sign($this->archive, '0.23.1', $this->secretKey);
        $otherKey = ReleaseSignature::publicKeyOf(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()));
        $this->assertRejected($signature, 'not one made with the key', $otherKey);
    }

    public function testRejectsWithoutPublicKey(): void
    {
        $signature = ReleaseSignature::sign($this->archive, '0.23.1', $this->secretKey);
        $this->assertRejected($signature, 'no public key', '');
    }

    public function testRejectsInvalidSignatureFile(): void
    {
        $this->assertRejected('', 'Invalid signature file');
        $this->assertRejected('{"format":"memo-release-1","version":"0.23.1","sha512":"x"}', 'Invalid signature file');
        $this->assertRejected(
            '{"format":"other","version":"0.23.1","sha512":"x","signature":"' . base64_encode(str_repeat('x', 64)) . '"}',
            'Invalid signature file',
        );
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
