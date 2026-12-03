<?php

/*
 * Usage: php scripts/build_release.php [v1.2.3 | v1.2.3-rc4 | v1.2.3-dev5 | v1.2.3-rc4-dev5]
 *
 * Builds a production release of the current branch as release/memo-1.2.3.zip: pulls the branch, checks and tests
 * the code, builds it, and copies it to release/memo-1.2.3, where it installs the production dependencies.
 * The working copy keeps its dev dependencies, also when the build fails or is interrupted.
 *
 * With a tag (the "v" may be omitted), the build gets its version, and after a successful build the tag is
 * created on HEAD and pushed. The tag must match ApiController::VERSION, and be built on its release/x.y branch.
 * Building an existing tag again is allowed on the commit it points to. Without a tag, the version is "dev",
 * and the release is release/memo-dev.zip.
 *
 * A test build, with "-devN" at the end of the version, gets no tag, and is built from any branch, without pulling it,
 * but still of a commit, and of the minor version of ApiController::VERSION. It is ordered before the release it leads
 * to, e.g. 1.2.3-rc5-dev6 before 1.2.3-rc5, so a test server can be updated to each next one.
 *
 * A tagged release and a test build are signed (see App\Utils\ReleaseSignature) with the key from .release-signing.key, whose public
 * key the servers have as APP_RELEASE_PUBLIC_KEY. The signature is printed in the entry of the release for the list
 * of releases (see App\Services\Release\ReleaseList), to be published there together with the archive.
 * A "dev" release is not signed, so it cannot be installed by the app.
 */

use App\Utils\ReleaseSignature;

error_reporting(E_ALL);
ini_set('display_errors', 1);

(function () {
    $startTime = microtime(true);

    $formatTime = fn(float $time): string => number_format(microtime(true) - $time, 2) . 's';

    $color = fn(string $message, bool $ok = false): string => "\e[0;" . ($ok ? 32 : 31) . "m$message\e[0m";

    $exit = function (string $error) use ($color): never {
        echo "\n{$color("\n$error")}\n\n";
        die(1);
    };

    if (!chdir(dirname(__DIR__))) {
        $exit('Cannot change working directory');
    }


    $exec = function (string $command, bool $noSkip = true, bool $echoOutput = false) use ($exit, $formatTime): array {
        echo str_pad("\n> $command ", 75, '.') . ' ';
        if (!$noSkip) {
            echo '(skipped)';
            return [];
        }
        $execStartTime = microtime(true);
        // No stdin — an interactive prompt would hang forever with its question invisible in the pipe.
        exec("$command </dev/null 2>&1", $output, $code);
        if ($code !== 0) {
            $exit("\n" . implode("\n", $output));
        }
        echo 'OK ' . str_pad("({$formatTime($execStartTime)})", 8, ' ', STR_PAD_LEFT);
        if ($echoOutput) {
            echo "\n" . implode("\n", array_map(fn(string $line) => "| $line", $output ?: ['(no output)']));
        }
        return $output;
    };

    /** A step done here rather than by a command, shown the same way. */
    $step = function (string $label, Closure $step) use ($exit, $formatTime): mixed {
        echo str_pad("\n> $label ", 75, '.') . ' ';
        $stepStartTime = microtime(true);
        try {
            $result = $step();
        } catch (Throwable $exception) {
            $exit($exception->getMessage());
        }
        echo 'OK ' . str_pad("({$formatTime($stepStartTime)})", 8, ' ', STR_PAD_LEFT);
        return $result;
    };

    $version = (function () use ($exit): string {
        $args = array_slice($_SERVER['argv'], 1);
        if (!$args) {
            return 'dev';
        }
        if (count($args) > 1 || !preg_match('/^v?(\d+\.\d+\.\d+(?:-rc\d+)?(?:-dev\d+)?)$/', $args[0], $match)) {
            $exit('Usage: php scripts/build_release.php [v1.2.3 | v1.2.3-rc4 | v1.2.3-dev5 | v1.2.3-rc4-dev5]');
        }
        return $match[1];
    })();
    $isTestBuild = str_contains($version, '-dev');
    $tag = ($version === 'dev' || $isTestBuild) ? null : "v$version";
    $isSigned = $version !== 'dev';
    $releaseName = "memo-$version";
    $releaseDir = "release/$releaseName";

    $knownPublicFiles = array_fill_keys([
        'public/.htaccess',
        'public/build/manifest.json',
        'public/docs/.markdownlint.json',
        'public/index.php',
        'public/robots.txt',
    ], true);
    $scanPublic = function (\Closure $scanPublic, string $dirPath = 'public') use (&$knownPublicFiles, $exit): void {
        foreach (scandir($dirPath) as $fileName) {
            if ($fileName === '.' || $fileName === '..') {
                continue;
            }
            $filePath = "$dirPath/$fileName";

            if (is_dir($filePath)) {
                $scanPublic($scanPublic, $filePath);
                continue;
            }
            if (array_key_exists($filePath, $knownPublicFiles)) {
                $knownPublicFiles[$filePath] = false;
                continue;
            }
            if (!in_array(
                pathinfo($filePath, PATHINFO_EXTENSION),
                ['css', 'js', 'map', 'md', 'png', 'svg'],
            )) {
                $exit("Unexpected public file: $filePath");
            }
        }
        if (str_contains($dirPath, '/')) {
            return;
        }
        if ($missingPublicFiles = array_filter($knownPublicFiles)) {
            $exit('Missing public files: ' . implode(', ', array_keys($missingPublicFiles)));
        }
    };

    $verifyGit = function () use ($exit): string {
        $branch = null;
        $changes = [];
        foreach (file('storage/app/git-version.txt', FILE_IGNORE_NEW_LINES) as $line) {
            if ($branch) {
                $changes[] = trim($line);
            } elseif (preg_match('/^## (.+?)(?:\.\.\.|$)/', $line, $matches)) {
                $branch = $matches[1];
            }
        }
        $changes = array_diff($changes, [
            // temp ignore changes:
            // 'M scripts/build_release.php',
        ]);
        if (!$branch) {
            $exit('Unknown git branch in git-version.txt');
        } elseif ($changes) {
            $exit('Changed git tracked files: ' . implode(', ', $changes));
        }
        return $branch;
    };

    /** @return string the minor version, "1.2" */
    $verifyMinorVersion = function (string $version) use ($exit): string {
        $minorVersion = preg_replace('/^(\d+\.\d+)\..+$/', '$1', $version);
        $apiControllerCode = file_get_contents('app/Http/Controllers/ApiController.php');
        if (!preg_match("/^\s+final public const string VERSION = '(\d+\.\d+)\.x';$/m", $apiControllerCode, $match)) {
            $exit('Cannot find VERSION in ApiController');
        }
        if ($match[1] !== $minorVersion) {
            $exit("Version $version does not match ApiController::VERSION {$match[1]}.x");
        }
        return $minorVersion;
    };

    /** Checks that the tag can be put on HEAD. Returns whether it is there already (the tag is built again). */
    $verifyTag = function (string $tag) use ($exec, $exit, $verifyMinorVersion): bool {
        $minorVersion = $verifyMinorVersion(substr($tag, 1));
        $branch = $exec('git rev-parse --abbrev-ref HEAD')[0] ?? '';
        if ($branch !== "release/$minorVersion") {
            $exit("Tag $tag must be built on branch release/$minorVersion, not $branch");
        }
        if (($exec('git rev-list --count @{upstream}..HEAD')[0] ?? '') !== '0') {
            $exit("Branch $branch has commits that are not pushed");
        }
        if (!$exec("git tag --list $tag")) {
            return false;
        }
        if (!in_array($tag, $exec('git tag --points-at HEAD'), true)) {
            $exit("Tag $tag already exists on another commit");
        }
        return true;
    };

    // A test build is of the commit here, whatever its branch, which may not even be pushed.
    $exec('git pull --ff-only', !$isTestBuild, echoOutput: true);
    // All the tags of origin, so that the tag is checked also against one made elsewhere. One there on another commit
    // than here fails the fetch, as it would replace the one here.
    $exec('git fetch --tags origin', (bool)$tag);
    $tagExists = $tag && $verifyTag($tag);
    if ($isTestBuild) {
        $verifyMinorVersion($version);
    }
    // Read before the build, so that a missing key does not show only at its end. The class is loaded only now,
    // from the code that is built, after the pull.
    $signingKey = $isSigned ? $step('read the signing key', function (): string {
        require_once 'app/Utils/ReleaseSignature.php';
        if (!file_exists('.release-signing.key')) {
            throw new RuntimeException('There is no .release-signing.key, make it with php scripts/release_signing_key.php');
        }
        return ReleaseSignature::readSecretKey('.release-signing.key');
    }) : null;

    $exec('rm -rf release');
    $exec("mkdir -p $releaseDir/");
    $exec('composer install -n -q');

    $exec('php vendor/bin/pint --test');
    $exec('php -d memory_limit=512M vendor/bin/phpstan');
    $exec('php vendor/bin/phpunit');

    $exec('pnpm run build');

    $exec('pnpm audit --prod',  echoOutput: true);
    $exec('composer audit --no-dev -f plain --abandoned=report',  echoOutput: true);

    $exec('php artisan l5-swagger:generate');

    $exec('touch storage/app/fresh-release.txt');
    $exec('git log -1 --format="%H%n%ci" > storage/app/git-version.txt');
    $exec('git status -b --porcelain >> storage/app/git-version.txt');

    $scanPublic($scanPublic);
    $branch = $verifyGit();

    $exec("cp -r app/ bootstrap/ config/ database/ $releaseDir/");
    $exec("cp -r public/ resources/ routes/ storage/ $releaseDir/");
    $exec("cp artisan composer.json composer.lock $releaseDir/");
    $exec("rm -rf $releaseDir/storage/logs/*.log");
    // Sessions, compiled views and cache of the working copy.
    $exec("find $releaseDir/storage/framework -type f ! -name .gitignore -delete");
    $exec("rm -rf $releaseDir/database/dumps");
    $exec("rm -rf $releaseDir/database/integration_events");
    $exec("rm -rf $releaseDir/public/storage/*");
    $exec("rm -f $releaseDir/app/Console/Commands/DevCommand.php");
    // In the release only, so that the working copy stays "dev" (see App\Utils\AppVersion), as does a "dev" release,
    // which has no file.
    $exec("rm -f $releaseDir/storage/app/app-version.txt");
    $exec("echo $version > $releaseDir/storage/app/app-version.txt", $isSigned);

    // No scripts, as artisan (package:discover) cannot run there without .env. The manifests copied from the working
    // copy list its dev packages, so they go. The package manifest is built here, as the app would only build it if
    // it was missing on the server. The compiled services manifest is compiled by the app when its providers change.
    $exec("cd $releaseDir && composer install -n -q --no-dev --no-scripts");
    $exec("rm -f $releaseDir/bootstrap/cache/*.php");
    $exec("cd $releaseDir && php -r " . escapeshellarg(
        'require "vendor/autoload.php"; (new Illuminate\Foundation\PackageManifest('
        . 'new Illuminate\Filesystem\Filesystem(), getcwd(), getcwd() . "/bootstrap/cache/packages.php"))->build();',
    ));

    $exec("cd release && zip -r4 $releaseName.zip $releaseName/");
    $listEntry = ($signingKey === null) ? null
        : $step("sign release/$releaseName.zip", function () use ($releaseName, $version, $signingKey): string {
            $archive = "release/$releaseName.zip";
            $signature = ReleaseSignature::sign($archive, $version, $signingKey);
            // As the server will check it.
            ReleaseSignature::verify($archive, $version, $signature, ReleaseSignature::publicKeyOf($signingKey));
            return json_encode(
                ['version' => $version, 'url' => "$releaseName.zip", 'signature' => $signature],
                JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            );
        });

    if ($tag) {
        $exec("git tag $tag", !$tagExists);
        $exec("git push origin $tag", echoOutput: true);
    }

    echo "\n";

    $built = match (true) {
        (bool)$tag => "tag {$color($tag, !str_contains($tag, '-rc'))}",
        $isTestBuild => "test build {$color($version)}, no tag",
        default => "no tag (version {$color('dev')})",
    };
    $file = "release/$releaseName.zip" . (($listEntry === null) ? ' (not signed)' : '');
    echo "\n\nBuild finished for branch $branch, $built: $file ({$formatTime($startTime)})\n\n";
    if ($listEntry !== null) {
        echo "Its entry for the list of releases, with the url relative to the list:\n\n$listEntry\n\n";
    }
})();
