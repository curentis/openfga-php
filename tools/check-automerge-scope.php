<?php

declare(strict_types=1);

/*
 * Auto-merge scope gate for the OpenFGA API sync.
 *
 * Usage: php check-automerge-scope.php [--repo DIR] [--base REV] [--head REV] [--upstream-repo DIR]
 *
 * Exit 0: in scope. Exit 1: needs a human. Exit 2: the check could not run (treat as 1).
 *
 * Always run the copy taken from the base branch, never the one in the branch under review.
 * It reads git objects only and never executes anything from either revision. --upstream-repo is a
 * clone of https://github.com/openfga/api whose `main` branch holds the official history; it is
 * required when the vendored spec changes.
 */

require __DIR__ . '/AutomergeScopePolicy.php';

use Curentis\OpenFga\Tools\AutomergeScopePolicy;

const SPEC_FILE = 'spec/openapi.json';
const PIN_FILE = 'spec/SOURCE';
const UPSTREAM_SPEC_FILE = 'docs/openapiv3/apidocs.openapi.json';

/**
 * Runs git without a shell.
 *
 * @param list<string> $arguments
 *
 * @return array{int, string} exit code and standard output
 */
function automergeScopeGit(string $directory, array $arguments): array
{
    $environment = getenv();
    unset(
        $environment['GIT_DIR'],
        $environment['GIT_WORK_TREE'],
        $environment['GIT_COMMON_DIR'],
        $environment['GIT_OBJECT_DIRECTORY'],
        $environment['GIT_ALTERNATE_OBJECT_DIRECTORIES'],
    );
    // Files rather than pipes: no deadlock on large blobs or a chatty stderr.
    $output = tmpfile();
    $errors = tmpfile();
    if ($output === false || $errors === false) {
        throw new RuntimeException('cannot create a temporary file');
    }
    $process = proc_open(
        ['git', '--no-replace-objects', '-C', $directory, ...$arguments],
        [1 => $output, 2 => $errors],
        $pipes,
        null,
        $environment,
    );
    if ($process === false) {
        throw new RuntimeException('cannot start git');
    }
    $code = proc_close($process);
    rewind($output);
    $contents = stream_get_contents($output);
    if ($contents === false) {
        throw new RuntimeException('cannot read the output of git');
    }

    return [$code, $contents];
}

/**
 * @param list<string> $arguments
 */
function automergeScopeRead(string $directory, array $arguments): string
{
    [$code, $output] = automergeScopeGit($directory, $arguments);
    if ($code !== 0) {
        throw new RuntimeException('git ' . implode(' ', $arguments) . ' failed in ' . $directory);
    }

    return $output;
}

function automergeScopeResolve(string $repository, string $revision): string
{
    return trim(automergeScopeRead($repository, ['rev-parse', '--verify', '--quiet', '--end-of-options', $revision . '^{commit}']));
}

function automergeScopePin(string $repository, string $commit): string
{
    $pin = automergeScopeRead($repository, ['cat-file', 'blob', $commit . ':' . PIN_FILE]);
    if (preg_match('#\Aopenfga/api@([0-9a-f]{40})\n?\z#', $pin, $match) !== 1) {
        throw new RuntimeException(PIN_FILE . ' at ' . $commit . ' is not "openfga/api@<40 hex characters>"');
    }

    return $match[1];
}

/**
 * @return list<string> the command line after the script name
 */
function automergeScopeArguments(mixed $argv): array
{
    $arguments = array_map(
        static fn(mixed $argument): string => is_string($argument) ? $argument : '',
        array_values(is_array($argv) ? $argv : []),
    );

    return array_slice($arguments, 1);
}

try {
    $options = ['--repo' => '.', '--base' => 'origin/main', '--head' => 'HEAD', '--upstream-repo' => ''];
    $arguments = automergeScopeArguments($_SERVER['argv'] ?? []);
    for ($i = 0; $i < count($arguments); $i += 2) {
        $name = $arguments[$i];
        $value = $arguments[$i + 1] ?? '';
        if (!isset($options[$name]) || $value === '') {
            throw new RuntimeException('usage: [--repo DIR] [--base REV] [--head REV] [--upstream-repo DIR]');
        }
        $options[$name] = $value;
    }

    $repository = $options['--repo'];
    $upstream = $options['--upstream-repo'];
    $base = automergeScopeResolve($repository, $options['--base']);
    $head = automergeScopeResolve($repository, $options['--head']);
    echo "automerge scope: base={$base} head={$head}\n";

    $errors = [];
    if (automergeScopeGit($repository, ['merge-base', '--is-ancestor', $base, $head])[0] !== 0) {
        $errors[] = 'the base is not an ancestor of the head: update the branch first';
    }

    $changes = [];
    $raw = automergeScopeRead($repository, ['diff-tree', '-r', '-z', '--no-renames', '--full-index', '--ignore-submodules=none', $base, $head]);
    $fields = explode("\0", $raw);
    for ($i = 0; $i + 1 < count($fields); $i += 2) {
        if (preg_match('/\A:(\d{6}) (\d{6}) ([0-9a-f]+) ([0-9a-f]+) ([A-Z])\z/', $fields[$i], $match) !== 1) {
            throw new RuntimeException('unexpected git diff-tree output');
        }
        [, $oldMode, $newMode, $oldBlob, $newBlob, $status] = $match;
        $changes[] = [
            'status' => $status,
            'oldMode' => $oldMode,
            'newMode' => $newMode,
            'path' => $fields[$i + 1],
            'old' => $oldMode === '100644' ? automergeScopeRead($repository, ['cat-file', 'blob', $oldBlob]) : '',
            'new' => $newMode === '100644' ? automergeScopeRead($repository, ['cat-file', 'blob', $newBlob]) : '',
        ];
    }

    $basePaths = [];
    foreach (explode("\0", automergeScopeRead($repository, ['ls-tree', '-r', '-z', '--name-only', $base])) as $path) {
        if ($path !== '') {
            $basePaths[] = $path;
        }
    }
    $errors = [...$errors, ...(new AutomergeScopePolicy())->check($changes, $basePaths)];

    $changedPaths = array_column($changes, 'path');
    $specChanged = in_array(SPEC_FILE, $changedPaths, true) || in_array(PIN_FILE, $changedPaths, true);

    if ($upstream !== '') {
        // The vendored spec is a byte-for-byte copy of the upstream OpenAPI 3 document at the pin.
        $headPin = automergeScopePin($repository, $head);
        $basePin = automergeScopePin($repository, $base);
        if (automergeScopeGit($upstream, ['merge-base', '--is-ancestor', $headPin, 'refs/heads/main'])[0] !== 0) {
            $errors[] = PIN_FILE . ': ' . $headPin . ' is not on the main branch of openfga/api';
        } elseif (automergeScopeGit($upstream, ['merge-base', '--is-ancestor', $basePin, $headPin])[0] !== 0) {
            $errors[] = PIN_FILE . ': the new pin is older than, or unrelated to, the current one';
        } else {
            $official = automergeScopeRead($upstream, ['cat-file', 'blob', $headPin . ':' . UPSTREAM_SPEC_FILE]);
            if ($official !== automergeScopeRead($repository, ['cat-file', 'blob', $head . ':' . SPEC_FILE])) {
                $errors[] = SPEC_FILE . ': does not match ' . UPSTREAM_SPEC_FILE . ' at ' . $headPin;
            }
        }
    } elseif ($specChanged) {
        $errors[] = SPEC_FILE . ': the vendored spec changed, so --upstream-repo is required to verify it';
    }

    if ($errors !== []) {
        echo "automerge scope: NEEDS A HUMAN\n";
        foreach ($errors as $error) {
            echo '  - ' . AutomergeScopePolicy::printable($error) . "\n";
        }
        exit(1);
    }

    echo 'automerge scope: OK (' . count($changes) . " file(s))\n";
    exit(0);
} catch (Throwable $exception) {
    fwrite(STDERR, 'automerge scope: ERROR ' . AutomergeScopePolicy::printable($exception->getMessage()) . "\n");
    exit(2);
}
