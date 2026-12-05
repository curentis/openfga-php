<?php

declare(strict_types=1);

namespace Curentis\OpenFga\Tools;

/**
 * Prepares and verifies the automated patch release that goes with a dependency update.
 *
 * Needs full git history and tags. It also runs before `composer install`, so it must not
 * use any package. See docs/automation.md.
 */
final class ReleaseAutomation
{
    private const VERSION_FILE = 'src/Version.php';

    private const CHANGELOG_FILE = 'CHANGELOG.md';

    /** A change to any of these since the last release needs a person to choose the version. */
    private const PACKAGE_INPUTS = ['src', 'composer.json', 'LICENSE', 'NOTICE', '.gitattributes'];

    private const SEMVER_TAG = '/^v(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)$/';

    private const VERSION_CONSTANT = "/^(\\h*public const string VERSION = ')([^'\\n]*)(';)$/m";

    private const NOTE = '- Updated the locked dependency versions used to develop and test the SDK.'
        . ' The library\'s code and its Composer requirements are unchanged.';

    public function __construct(private readonly string $root) {}

    /**
     * Bumps the patch version in the working tree and adds its changelog section.
     *
     * Nothing is written unless every check passes.
     *
     * @return string the tag to create after the change is merged, e.g. v1.0.1
     *
     * @throws ReleaseDeclinedException
     */
    public function prepare(string $date): string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) !== 1) {
            throw new \InvalidArgumentException('The release date must be YYYY-MM-DD.');
        }

        $latest = $this->latestTag('HEAD');
        // Compares the tag with the working tree, so uncommitted edits count too.
        $this->requireNoUnreleasedChanges($latest);

        $versionFile = $this->readFile(self::VERSION_FILE);
        $current = $this->requireVersionOfTag($versionFile, $latest);
        $next = $this->nextPatch($current);

        $changelog = $this->releaseChangelog($this->readFile(self::CHANGELOG_FILE), $current, $next, $date);

        $this->writeFile(self::VERSION_FILE, $this->replaceVersion($versionFile, $next));
        $this->writeFile(self::CHANGELOG_FILE, $changelog);

        return 'v' . $next;
    }

    /**
     * Checks that a commit on main is exactly a prepared patch release.
     *
     * @return string|null the tag to create, or null when there is nothing to tag
     *
     * @throws ReleaseDeclinedException
     */
    public function verifyMerge(string $commit): ?string
    {
        $sha = trim($this->git('rev-parse', '--verify', '--end-of-options', $commit . '^{commit}'));
        $shas = explode(' ', trim($this->git('rev-list', '--parents', '-n', '1', $sha)));
        if (count($shas) !== 2) {
            throw new ReleaseDeclinedException('the commit must have exactly one parent (squash merge).');
        }
        $parent = $shas[1];

        $changes = explode("\n", trim($this->git('diff', '--name-status', '--no-renames', $parent, $sha)));
        sort($changes);
        if ($changes === ["M\tcomposer.lock"]) {
            return null;
        }
        if ($changes !== ["M\t" . self::CHANGELOG_FILE, "M\tcomposer.lock", "M\t" . self::VERSION_FILE]) {
            throw new ReleaseDeclinedException('unexpected change set: ' . implode(', ', $changes));
        }

        foreach ($this->tags('--points-at', $sha) as $tag) {
            if (preg_match(self::SEMVER_TAG, $tag) === 1) {
                return null;
            }
        }

        $latest = $this->latestTag($parent);
        // Anything that reached main while the pull request was open must not ship as a patch.
        $this->requireNoUnreleasedChanges($latest, $parent);

        $before = $this->show($parent, self::VERSION_FILE);
        $current = $this->requireVersionOfTag($before, $latest);
        $next = $this->nextPatch($current);

        $after = $this->show($sha, self::VERSION_FILE);
        if ($this->versionIn($after) !== $next) {
            throw new ReleaseDeclinedException("Version::VERSION is not the next patch version {$next}.");
        }
        if ($this->replaceVersion($before, $next) !== $after) {
            throw new ReleaseDeclinedException(self::VERSION_FILE . ' changes more than the version constant.');
        }

        $changelog = $this->show($sha, self::CHANGELOG_FILE);
        $heading = '/^## \[' . preg_quote($next, '/') . '\] - (\d{4}-\d{2}-\d{2})$/m';
        $expected = preg_match($heading, $changelog, $match) === 1
            ? $this->releaseChangelog($this->show($parent, self::CHANGELOG_FILE), $current, $next, $match[1])
            : null;
        if ($changelog !== $expected) {
            throw new ReleaseDeclinedException(self::CHANGELOG_FILE . ' is not the generated release section.');
        }

        return 'v' . $next;
    }

    private function releaseChangelog(string $changelog, string $current, string $next, string $date): string
    {
        $unreleased = '/^## \[Unreleased\]\n(.*?)(?=^## )/ms';
        if (
            substr_count($changelog, "## [Unreleased]\n") !== 1
            || preg_match($unreleased, $changelog, $section, PREG_OFFSET_CAPTURE) !== 1
        ) {
            throw new ReleaseDeclinedException(
                'CHANGELOG.md needs one "## [Unreleased]" section followed by a release section.',
            );
        }
        [$entries, $offset] = $section[1];
        if (trim($entries) !== '') {
            throw new ReleaseDeclinedException('CHANGELOG.md has entries under "## [Unreleased]".');
        }
        if (str_contains($changelog, "## [{$next}]")) {
            throw new ReleaseDeclinedException("CHANGELOG.md already has a section for {$next}.");
        }

        $link = '/^\[Unreleased\]: (\S+)\/compare\/v' . preg_quote($current, '/') . '\.\.\.HEAD$/m';
        if (preg_match_all($link, $changelog, $links, PREG_SET_ORDER) !== 1) {
            throw new ReleaseDeclinedException("CHANGELOG.md has no [Unreleased] compare link from v{$current}.");
        }
        [$oldLink, $repository] = $links[0];

        $end = $offset + strlen($entries);
        $changelog = substr($changelog, 0, $end)
            . "## [{$next}] - {$date}\n\n### Changed\n\n" . self::NOTE . "\n\n"
            . substr($changelog, $end);

        return str_replace(
            $oldLink,
            "[Unreleased]: {$repository}/compare/v{$next}...HEAD\n"
                . "[{$next}]: {$repository}/compare/v{$current}...v{$next}",
            $changelog,
        );
    }

    private function versionIn(string $versionFile): string
    {
        if (preg_match_all(self::VERSION_CONSTANT, $versionFile, $matches, PREG_SET_ORDER) !== 1) {
            throw new ReleaseDeclinedException(self::VERSION_FILE . ' has no single VERSION constant.');
        }

        return $matches[0][2];
    }

    private function replaceVersion(string $versionFile, string $version): string
    {
        return (string) preg_replace_callback(
            self::VERSION_CONSTANT,
            static fn(array $match): string => $match[1] . $version . $match[3],
            $versionFile,
        );
    }

    private function nextPatch(string $version): string
    {
        $parts = explode('.', $version);
        $patch = (int) array_pop($parts);
        $parts[] = (string) ($patch + 1);

        return implode('.', $parts);
    }

    private function requireVersionOfTag(string $versionFile, string $tag): string
    {
        $version = $this->versionIn($versionFile);
        if ('v' . $version !== $tag) {
            throw new ReleaseDeclinedException("Version::VERSION {$version} does not match the latest tag {$tag}.");
        }

        return $version;
    }

    private function latestTag(string $commit): string
    {
        $tags = array_values(array_filter(
            $this->tags(),
            static fn(string $tag): bool => preg_match(self::SEMVER_TAG, $tag) === 1,
        ));
        usort($tags, static fn(string $a, string $b): int => version_compare(substr($b, 1), substr($a, 1)));

        $latest = $tags[0] ?? throw new ReleaseDeclinedException('no vX.Y.Z tag exists yet.');
        if ($this->run('merge-base', '--is-ancestor', $latest, $commit)[0] !== 0) {
            throw new ReleaseDeclinedException("the latest tag {$latest} is not an ancestor of {$commit}.");
        }

        return $latest;
    }

    /**
     * @return list<string>
     */
    private function tags(string ...$filter): array
    {
        $output = trim($this->git('tag', '--list', ...array_values($filter)));

        return $output === '' ? [] : explode("\n", $output);
    }

    /**
     * Without a commit, the tag is compared with the working tree.
     */
    private function requireNoUnreleasedChanges(string $tag, ?string $commit = null): void
    {
        $revisions = $commit === null ? [$tag] : [$tag, $commit];
        if ($this->run('diff', '--quiet', ...[...$revisions, '--', ...self::PACKAGE_INPUTS])[0] !== 0) {
            throw new ReleaseDeclinedException(
                "unreleased changes since {$tag} in: " . implode(', ', self::PACKAGE_INPUTS),
            );
        }
    }

    private function show(string $commit, string $path): string
    {
        return $this->git('cat-file', 'blob', $commit . ':' . $path);
    }

    private function readFile(string $path): string
    {
        $contents = file_get_contents($this->root . '/' . $path);
        if ($contents === false) {
            throw new \RuntimeException("Cannot read {$path}.");
        }

        return $contents;
    }

    private function writeFile(string $path, string $contents): void
    {
        if (file_put_contents($this->root . '/' . $path, $contents) === false) {
            throw new \RuntimeException("Cannot write {$path}.");
        }
    }

    private function git(string ...$arguments): string
    {
        [$status, $output, $error] = $this->run(...$arguments);
        if ($status !== 0) {
            throw new \RuntimeException('git ' . implode(' ', $arguments) . ' failed: ' . trim($error));
        }

        return $output;
    }

    /**
     * Runs git without a shell.
     *
     * @return array{int, string, string}
     */
    private function run(string ...$arguments): array
    {
        $environment = getenv();
        // An inherited GIT_DIR (for example from a git hook) would override -C.
        unset($environment['GIT_DIR'], $environment['GIT_WORK_TREE'], $environment['GIT_INDEX_FILE']);

        $process = proc_open(
            ['git', '-C', $this->root, ...array_values($arguments)],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $environment,
        );
        if ($process === false) {
            throw new \RuntimeException('Cannot start git.');
        }
        $output = $this->readPipe($pipes, 1);
        $error = $this->readPipe($pipes, 2);

        return [proc_close($process), $output, $error];
    }

    /**
     * Takes mixed because not every supported analyser version types proc_open's $pipes.
     */
    private function readPipe(mixed $pipes, int $descriptor): string
    {
        $pipe = is_array($pipes) ? ($pipes[$descriptor] ?? null) : null;
        if (!is_resource($pipe)) {
            throw new \RuntimeException('Cannot read from git.');
        }

        return (string) stream_get_contents($pipe);
    }
}
