<?php

namespace App\Utils;

use RuntimeException;

/**
 * The signature of a release archive. scripts/build_release.php makes it for each tagged release, and prints it with
 * the entry of the release for the list of releases (see App\Services\Release\ReleaseList). The server checks it
 * before it installs the archive: with the code already installed there and the public key of its configuration
 * (APP_RELEASE_PUBLIC_KEY), never with the code of the archive, which is not yet known to be genuine. The key is not
 * in the code, so that whoever builds the releases has their own, and a leaked key can be replaced on the servers
 * without a release.
 *
 * Ed25519 over the version and the SHA-512 of the archive, so a signature fits neither another archive nor another
 * version. It is short (base64 of 64 bytes), so it goes on the list next to the version, and the list itself need
 * not be trusted: an entry that lies about its version or its archive does not match its signature.
 *
 * It uses no framework, as the build script loads this file on its own.
 */
final class ReleaseSignature
{
    private const string FORMAT = 'memo-release-1';

    /** @return string base64 of the signature, as on the list of releases */
    public static function sign(string $archivePath, string $version, string $secretKey): string
    {
        self::checkVersion($version);
        return base64_encode(sodium_crypto_sign_detached(
            self::message($version, self::sha512($archivePath)),
            $secretKey,
        ));
    }

    /**
     * @param string $signature base64, as on the list of releases
     * @param ?string $publicKey base64, as printed by scripts/release_signing_key.php
     * @throws RuntimeException when the archive is not the one signed with the key as the version
     */
    public static function verify(string $archivePath, string $version, string $signature, ?string $publicKey): void
    {
        if ($publicKey === null || $publicKey === '') {
            throw new RuntimeException('There is no public key to check the signature with');
        }
        self::checkVersion($version);
        $signatureBytes = base64_decode($signature, strict: true);
        if (!is_string($signatureBytes) || strlen($signatureBytes) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new RuntimeException('Invalid signature');
        }
        $key = base64_decode($publicKey, strict: true);
        if (!is_string($key) || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new RuntimeException('Invalid public key');
        }
        if (!sodium_crypto_sign_verify_detached($signatureBytes, self::message($version, self::sha512($archivePath)), $key)) {
            throw new RuntimeException("The archive is not the one signed with the key as version $version");
        }
    }

    /** Reads the secret key from its file, as scripts/release_signing_key.php writes it. */
    public static function readSecretKey(string $path): string
    {
        $content = is_file($path) ? file_get_contents($path) : false;
        $key = is_string($content) ? base64_decode(trim($content), strict: true) : false;
        if (!is_string($key) || strlen($key) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new RuntimeException("Invalid secret key file: $path");
        }
        return $key;
    }

    /** @return string base64 of the public key, as in APP_RELEASE_PUBLIC_KEY */
    public static function publicKeyOf(string $secretKey): string
    {
        return base64_encode(sodium_crypto_sign_publickey_from_secretkey($secretKey));
    }

    private static function message(string $version, string $sha512): string
    {
        return self::FORMAT . "\n$version\n$sha512";
    }

    private static function sha512(string $path): string
    {
        $hash = is_file($path) ? hash_file('sha512', $path) : false;
        if ($hash === false) {
            throw new RuntimeException("Cannot read the archive: $path");
        }
        return $hash;
    }

    private static function checkVersion(string $version): void
    {
        if (!preg_match('/^\d+\.\d+\.\d+(?:-rc\d+)?(?:-dev\d+)?$/', $version)) {
            throw new RuntimeException("Invalid release version: $version");
        }
    }
}
