<?php

/*
 * Usage: php scripts/release_signing_key.php
 *
 * Makes the key pair that signs the releases (see App\Utils\ReleaseSignature), unless there is one already.
 * The secret key goes to .release-signing.key, which is in .gitignore and is not copied into a release.
 * Prints the public key, to be put into APP_RELEASE_PUBLIC_KEY in the .env of the servers.
 *
 * To replace a leaked key, delete .release-signing.key, run this again, and put the new public key on the servers.
 */

use App\Utils\ReleaseSignature;

error_reporting(E_ALL);
ini_set('display_errors', 1);

require dirname(__DIR__) . '/app/Utils/ReleaseSignature.php';

$path = dirname(__DIR__) . '/.release-signing.key';
if (!file_exists($path)) {
    $keyPair = sodium_crypto_sign_keypair();
    // Readable by the owner only, from the moment it is created.
    $umask = umask(0077);
    try {
        if (file_put_contents($path, base64_encode(sodium_crypto_sign_secretkey($keyPair)) . "\n") === false) {
            exit(1);
        }
    } finally {
        umask($umask);
    }
    echo "Made the secret key in $path\n";
    echo "Keep a copy of it outside this working copy: without it, the servers take no more releases.\n\n";
}

echo "Public key, for APP_RELEASE_PUBLIC_KEY in the .env of the servers:\n"
    . ReleaseSignature::publicKeyOf(ReleaseSignature::readSecretKey($path)) . "\n";
