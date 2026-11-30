<?php

namespace App\Utils;

use RuntimeException;

/**
 * The signature of a release archive. scripts/build_release.php makes it for each tagged release, and the server
 * checks it before it installs the archive: with the code already installed there and the public key of its
 * configuration (APP_RELEASE_PUBLIC_KEY), never with the code of the archive, which is not yet known to be genuine.
 * The key is not in the code, so that whoever builds the releases has their own, and a leaked key can be replaced
 * on the servers without a release.
 *
 * Ed25519 over the version and the SHA-512 of the archive, so a signature fits neither another archive nor another
 * version. The signature file holds both, as JSON.
 *
 * It uses no framework, as the build script loads this file on its own.
 */
final class ReleaseSignature
{
    private const string FORMAT = 'memo-release-1';

    /** @return string the contents of the signature file */
    public static function sign(string $archivePath, string $version, string $secretKey): string
    {
        self::checkVersion($version);
        $sha512 = self::sha512($archivePath);
        return json_encode([
            'format' => self::FORMAT,
            'version' => $version,
            'sha512' => $sha512,
            'signature' => base64_encode(sodium_crypto_sign_detached(self::message($version, $sha512), $secretKey)),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * @param string $signature the contents of the signature file
     * @param ?string $publicKey base64, as printed by scripts/release_signing_key.php
     * @return string the version of the release
     * @throws RuntimeException when the archive is not one signed with the key
     */
    public static function verify(string $archivePath, string $signature, ?string $publicKey): string
    {
        if ($publicKey === null || $publicKey === '') {
            throw new RuntimeException('There is no public key to check the signature with');
        }
        $data = json_decode($signature, associative: true);
        $version = $data['version'] ?? null;
        $sha512 = $data['sha512'] ?? null;
        $signatureBytes = is_string($data['signature'] ?? null) ? base64_decode($data['signature'], strict: true) : false;
        if (
            ($data['format'] ?? null) !== self::FORMAT || !is_string($version) || !is_string($sha512)
            || !is_string($signatureBytes) || strlen($signatureBytes) !== SODIUM_CRYPTO_SIGN_BYTES
        ) {
            throw new RuntimeException('Invalid signature file');
        }
        self::checkVersion($version);
        $key = base64_decode($publicKey, strict: true);
        if (!is_string($key) || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new RuntimeException('Invalid public key');
        }
        if (!sodium_crypto_sign_verify_detached($signatureBytes, self::message($version, $sha512), $key)) {
            throw new RuntimeException('The signature is not one made with the key');
        }
        if (!hash_equals($sha512, self::sha512($archivePath))) {
            throw new RuntimeException('The archive is not the signed one');
        }
        return $version;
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
        if (!preg_match('/^\d+\.\d+\.\d+(?:-rc\d+)?$/', $version)) {
            throw new RuntimeException("Invalid release version: $version");
        }
    }
}
