<?php

declare(strict_types=1);

/*
 * Run from the repository root.
 *
 *   php tools/release-automation.php prepare <YYYY-MM-DD>
 *   php tools/release-automation.php verify-merge <commit>
 *
 * Prints the release tag (nothing when there is nothing to tag).
 * Exit 0: success. Exit 1: error. Exit 2: usage. Exit 3: declined, a person must release.
 */

use Curentis\OpenFga\Tools\ReleaseAutomation;
use Curentis\OpenFga\Tools\ReleaseDeclinedException;

// No Composer autoloader: this runs before any package is installed.
require __DIR__ . '/ReleaseDeclinedException.php';
require __DIR__ . '/ReleaseAutomation.php';

$arguments = $_SERVER['argv'] ?? null;
if (!is_array($arguments)) {
    $arguments = [];
}
$command = $arguments[1] ?? null;
$value = $arguments[2] ?? null;

if (!in_array($command, ['prepare', 'verify-merge'], true) || !is_string($value)) {
    fwrite(STDERR, "usage: release-automation.php prepare <YYYY-MM-DD> | verify-merge <commit>\n");
    exit(2);
}

$automation = new ReleaseAutomation((string) getcwd());

try {
    $tag = $command === 'prepare' ? $automation->prepare($value) : $automation->verifyMerge($value);
} catch (ReleaseDeclinedException $e) {
    fwrite(STDERR, 'declined: ' . $e->getMessage() . "\n");
    exit(3);
} catch (Throwable $e) {
    fwrite(STDERR, 'error: ' . $e->getMessage() . "\n");
    exit(1);
}

if ($tag === null) {
    fwrite(STDERR, "nothing to tag.\n");
    exit(0);
}

echo $tag . "\n";
