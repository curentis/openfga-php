<?php

declare(strict_types=1);

namespace Curentis\OpenFga\Tests\Unit\Tools;

use Curentis\OpenFga\Tools\ReleaseAutomation;
use Curentis\OpenFga\Tools\ReleaseDeclinedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every test builds a throwaway git repository; nothing else is touched.
 */
final class ReleaseAutomationTest extends TestCase
{
    private const REPOSITORY = 'https://github.com/example/sdk';

    private const NOTE = '- Updated the locked dependency versions used to develop and test the SDK.'
        . ' The library\'s code and its Composer requirements are unchanged.';

    private string $root;

    #[\Override]
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/openfga-release-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/src', 0o700, true);
        $this->git('init', '-q', '-b', 'main');
        $this->write('composer.json', "{}\n");
        $this->write('composer.lock', "lock 1\n");
        $this->write('src/Version.php', self::versionFile('1.0.0'));
        $this->write('src/Client.php', "<?php\n");
        $this->write('CHANGELOG.md', self::changelog());
        $this->commit('initial');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testPrepareBumpsThePatchVersionAndWritesTheChangelog(): void
    {
        $this->git('tag', 'v1.0.0');

        self::assertSame('v1.0.1', $this->automation()->prepare('2026-12-07'));
        self::assertSame(self::versionFile('1.0.1'), $this->read('src/Version.php'));

        $expected = "# Changelog\n\n"
            . "## [Unreleased]\n\n"
            . "## [1.0.1] - 2026-12-07\n\n"
            . "### Changed\n\n"
            . self::NOTE . "\n\n"
            . "## [1.0.0] - 2026-10-12\n\n"
            . "Initial release.\n\n"
            . '[Unreleased]: ' . self::REPOSITORY . "/compare/v1.0.1...HEAD\n"
            . '[1.0.1]: ' . self::REPOSITORY . "/compare/v1.0.0...v1.0.1\n"
            . '[1.0.0]: ' . self::REPOSITORY . "/releases/tag/v1.0.0\n";
        self::assertSame($expected, $this->read('CHANGELOG.md'));
    }

    public function testPrepareOrdersVersionsNumericallyAndIgnoresOtherTags(): void
    {
        $this->write('src/Version.php', self::versionFile('1.2.10'));
        $this->write('CHANGELOG.md', self::changelog('1.2.10'));
        $this->commit('release');
        foreach (['v1.2.9', 'v1.2.10', 'v9.0.0-beta.1', 'nightly'] as $tag) {
            $this->git('tag', $tag);
        }

        self::assertSame('v1.2.11', $this->automation()->prepare('2026-12-07'));
    }

    public function testPrepareAllowsUnreleasedChangesOutsideThePackageInputs(): void
    {
        $this->git('tag', 'v1.0.0');
        $this->write('README.md', "docs\n");
        $this->commit('docs');

        self::assertSame('v1.0.1', $this->automation()->prepare('2026-12-07'));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function unreleasedChanges(): iterable
    {
        yield 'source' => ['src/Client.php', "<?php // new\n", 'unreleased changes'];
        yield 'new source file' => ['src/Added.php', "<?php\n", 'unreleased changes'];
        yield 'requirements' => ['composer.json', "{\"require\":{}}\n", 'unreleased changes'];
        yield 'license' => ['LICENSE', "terms\n", 'unreleased changes'];
        yield 'notice' => ['NOTICE', "notice\n", 'unreleased changes'];
        yield 'package contents' => ['.gitattributes', "/x export-ignore\n", 'unreleased changes'];
        yield 'version file' => ['src/Version.php', self::versionFile('1.0.0') . "// x\n", 'unreleased changes'];
        yield 'changelog entry' => [
            'CHANGELOG.md',
            str_replace("## [Unreleased]\n", "## [Unreleased]\n\n- Pending.\n", self::changelog()),
            'Unreleased',
        ];
        yield 'no compare link' => [
            'CHANGELOG.md',
            str_replace('[Unreleased]: ', '[Other]: ', self::changelog()),
            'compare link',
        ];
        yield 'no unreleased heading' => [
            'CHANGELOG.md',
            str_replace("## [Unreleased]\n\n", '', self::changelog()),
            'Unreleased',
        ];
    }

    #[DataProvider('unreleasedChanges')]
    public function testPrepareDeclinesAndLeavesFilesAlone(string $path, string $contents, string $reason): void
    {
        $this->git('tag', 'v1.0.0');
        $this->write($path, $contents);
        $this->commit('change');
        $version = $this->read('src/Version.php');
        $changelog = $this->read('CHANGELOG.md');

        try {
            $this->automation()->prepare('2026-12-07');
            self::fail('Expected the release to be declined.');
        } catch (ReleaseDeclinedException $e) {
            self::assertStringContainsString($reason, $e->getMessage());
        }

        self::assertSame($version, $this->read('src/Version.php'));
        self::assertSame($changelog, $this->read('CHANGELOG.md'));
    }

    public function testPrepareDeclinesWithoutAVersionTag(): void
    {
        $this->expectException(ReleaseDeclinedException::class);
        $this->expectExceptionMessage('no vX.Y.Z tag');

        $this->automation()->prepare('2026-12-07');
    }

    public function testPrepareDeclinesWhenTheLatestTagIsNotAnAncestor(): void
    {
        $this->git('tag', 'v1.0.0');
        $this->git('switch', '-q', '-c', 'side');
        $this->write('composer.lock', "side\n");
        $this->commit('side');
        $this->git('tag', 'v1.1.0');
        $this->git('switch', '-q', 'main');

        $this->expectException(ReleaseDeclinedException::class);
        $this->expectExceptionMessage('not an ancestor');

        $this->automation()->prepare('2026-12-07');
    }

    public function testPrepareDeclinesWhenTheVersionConstantIsAheadOfTheLatestTag(): void
    {
        $this->write('src/Version.php', self::versionFile('1.1.0'));
        $this->commit('prepare 1.1.0');
        $this->git('tag', 'v1.0.0');

        $this->expectException(ReleaseDeclinedException::class);
        $this->expectExceptionMessage('does not match');

        $this->automation()->prepare('2026-12-07');
    }

    public function testPrepareRejectsAMalformedDate(): void
    {
        $this->git('tag', 'v1.0.0');

        $this->expectException(\InvalidArgumentException::class);

        $this->automation()->prepare("2026-12-07\n## [9.9.9]");
    }

    public function testVerifyMergeReturnsTheTagForAPreparedMerge(): void
    {
        $this->mergePreparedRelease();

        self::assertSame('v1.0.1', $this->automation()->verifyMerge('HEAD'));
    }

    public function testVerifyMergeHasNothingToTagForALockOnlyMerge(): void
    {
        $this->git('tag', 'v1.0.0');
        $this->write('composer.lock', "lock 2\n");
        $this->commit('deps');

        self::assertNull($this->automation()->verifyMerge('HEAD'));
    }

    public function testVerifyMergeHasNothingToDoWhenTheCommitIsAlreadyTagged(): void
    {
        $this->mergePreparedRelease();
        $this->git('tag', 'v1.0.1');

        self::assertNull($this->automation()->verifyMerge('HEAD'));
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function tamperedMerges(): iterable
    {
        yield 'extra file' => [['src/Client.php' => "<?php // sneaky\n"], 'unexpected change'];
        yield 'extra new file' => [['README.md' => "x\n"], 'unexpected change'];
        yield 'composer.json' => [['composer.json' => "{\"x\":1}\n"], 'unexpected change'];
        yield 'more than the version constant' => [
            ['src/Version.php' => self::versionFile('1.0.1') . "// sneaky\n"],
            'more than the version constant',
        ];
        yield 'minor bump' => [['src/Version.php' => self::versionFile('1.1.0')], 'next patch'];
        yield 'extra release notes' => [
            ['CHANGELOG.md' => self::releasedChangelog() . "extra\n"],
            'CHANGELOG.md is not',
        ];
        yield 'no release section' => [['CHANGELOG.md' => self::changelog() . "\n"], 'CHANGELOG.md is not'];
    }

    /**
     * @param array<string, string> $overrides
     */
    #[DataProvider('tamperedMerges')]
    public function testVerifyMergeDeclinesATamperedMerge(array $overrides, string $reason): void
    {
        $this->mergePreparedRelease($overrides);

        $this->expectException(ReleaseDeclinedException::class);
        $this->expectExceptionMessage($reason);

        $this->automation()->verifyMerge('HEAD');
    }

    public function testVerifyMergeDeclinesAVersionBumpWithoutTheLockFile(): void
    {
        $this->git('tag', 'v1.0.0');
        $this->automation()->prepare('2026-12-07');
        $this->commit('bump only');

        $this->expectException(ReleaseDeclinedException::class);
        $this->expectExceptionMessage('unexpected change');

        $this->automation()->verifyMerge('HEAD');
    }

    public function testVerifyMergeDeclinesWhenSourceLandedOnMainBeforeTheMerge(): void
    {
        $this->git('tag', 'v1.0.0');
        $this->write('src/Client.php', "<?php // feature\n");
        $this->commit('feat');
        $this->write('composer.lock', "lock 2\n");
        $this->write('src/Version.php', self::versionFile('1.0.1'));
        $this->write('CHANGELOG.md', self::releasedChangelog());
        $this->commit('deps');

        $this->expectException(ReleaseDeclinedException::class);
        $this->expectExceptionMessage('unreleased changes');

        $this->automation()->verifyMerge('HEAD');
    }

    public function testVerifyMergeDeclinesAMergeCommit(): void
    {
        $this->git('tag', 'v1.0.0');
        $this->git('switch', '-q', '-c', 'side');
        $this->write('composer.lock', "lock 2\n");
        $this->commit('side');
        $this->git('switch', '-q', 'main');
        $this->git('merge', '-q', '--no-ff', '-m', 'merge', 'side');

        $this->expectException(ReleaseDeclinedException::class);
        $this->expectExceptionMessage('one parent');

        $this->automation()->verifyMerge('HEAD');
    }

    public function testCommandPrintsTheTag(): void
    {
        $this->git('tag', 'v1.0.0');

        [$status, $out] = $this->command('prepare', '2026-12-07');

        self::assertSame([0, "v1.0.1\n"], [$status, $out]);
    }

    public function testCommandExitsThreeWhenDeclined(): void
    {
        [$status, $out, $err] = $this->command('prepare', '2026-12-07');

        self::assertSame([3, ''], [$status, $out]);
        self::assertStringContainsString('declined:', $err);
    }

    public function testCommandPrintsNothingWhenThereIsNothingToTag(): void
    {
        $this->git('tag', 'v1.0.0');
        $this->write('composer.lock', "lock 2\n");
        $this->commit('deps');

        [$status, $out] = $this->command('verify-merge', 'HEAD');

        self::assertSame([0, ''], [$status, $out]);
    }

    public function testCommandExitsOneOnAnUnknownCommit(): void
    {
        [$status] = $this->command('verify-merge', '--output=/dev/null');

        self::assertSame(1, $status);
    }

    public function testCommandExitsTwoOnUsageErrors(): void
    {
        [$status, , $err] = $this->command('publish', 'x');

        self::assertSame(2, $status);
        self::assertStringContainsString('usage:', $err);
    }

    private static function versionFile(string $version): string
    {
        return "<?php\n\nfinal class Version\n{\n    public const string VERSION = '{$version}';\n}\n";
    }

    private static function changelog(string $version = '1.0.0'): string
    {
        return "# Changelog\n\n"
            . "## [Unreleased]\n\n"
            . "## [{$version}] - 2026-10-12\n\n"
            . "Initial release.\n\n"
            . '[Unreleased]: ' . self::REPOSITORY . "/compare/v{$version}...HEAD\n"
            . "[{$version}]: " . self::REPOSITORY . "/releases/tag/v{$version}\n";
    }

    private static function releasedChangelog(): string
    {
        return str_replace(
            [
                "## [Unreleased]\n\n",
                "/compare/v1.0.0...HEAD\n",
            ],
            [
                "## [Unreleased]\n\n## [1.0.1] - 2026-12-07\n\n### Changed\n\n" . self::NOTE . "\n\n",
                "/compare/v1.0.1...HEAD\n[1.0.1]: " . self::REPOSITORY . "/compare/v1.0.0...v1.0.1\n",
            ],
            self::changelog(),
        );
    }

    /**
     * The squash merge of the bot's pull request, as it lands on main.
     *
     * @param array<string, string> $overrides
     */
    private function mergePreparedRelease(array $overrides = []): void
    {
        $this->git('tag', 'v1.0.0');
        $this->write('composer.lock', "lock 2\n");
        $this->automation()->prepare('2026-12-07');
        foreach ($overrides as $path => $contents) {
            $this->write($path, $contents);
        }
        $this->commit('chore(deps): update composer dependencies');
    }

    private function automation(): ReleaseAutomation
    {
        return new ReleaseAutomation($this->root);
    }

    private function write(string $path, string $contents): void
    {
        file_put_contents($this->root . '/' . $path, $contents);
    }

    private function read(string $path): string
    {
        return (string) file_get_contents($this->root . '/' . $path);
    }

    private function commit(string $message): void
    {
        $this->git('add', '-A');
        $this->git('commit', '-q', '-m', $message);
    }

    private function git(string ...$arguments): void
    {
        [$status, , $err] = $this->execute(['git', ...array_values($arguments)]);
        self::assertSame(0, $status, 'git ' . implode(' ', $arguments) . ': ' . $err);
    }

    /**
     * @return array{int, string, string}
     */
    private function command(string ...$arguments): array
    {
        $script = dirname(__DIR__, 3) . '/tools/release-automation.php';

        return $this->execute([PHP_BINARY, $script, ...array_values($arguments)]);
    }

    /**
     * @param list<string> $command
     *
     * @return array{int, string, string}
     */
    private function execute(array $command): array
    {
        // A fixed environment: the developer's git config and any GIT_DIR must not leak in.
        $environment = [
            'PATH' => (string) getenv('PATH'),
            'HOME' => $this->root,
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_CONFIG_SYSTEM' => '/dev/null',
            'GIT_AUTHOR_NAME' => 'test',
            'GIT_AUTHOR_EMAIL' => 'test@example.invalid',
            'GIT_COMMITTER_NAME' => 'test',
            'GIT_COMMITTER_EMAIL' => 'test@example.invalid',
        ];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root, $environment);
        self::assertIsResource($process);
        $out = $this->readPipe($pipes, 1);
        $err = $this->readPipe($pipes, 2);

        return [proc_close($process), $out, $err];
    }

    private function readPipe(mixed $pipes, int $descriptor): string
    {
        $pipe = is_array($pipes) ? ($pipes[$descriptor] ?? null) : null;
        self::assertIsResource($pipe);

        return (string) stream_get_contents($pipe);
    }

    private function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            $entries = scandir($path);
            foreach ($entries !== false ? $entries : [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $this->remove($path . '/' . $entry);
                }
            }
            rmdir($path);

            return;
        }
        // git object files are read-only; unlink only needs the directory to be writable.
        unlink($path);
    }
}
