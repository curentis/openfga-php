<?php

declare(strict_types=1);

namespace Curentis\OpenFga\Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;

/**
 * Runs tools/check-automerge-scope.php against throwaway git repositories.
 */
final class CheckAutomergeScopeScriptTest extends TestCase
{
    private const SPEC_PATH = 'docs/openapiv3/apidocs.openapi.json';

    private string $work = '';

    #[\Override]
    protected function setUp(): void
    {
        $this->work = sys_get_temp_dir() . '/openfga-scope-' . bin2hex(random_bytes(6));
        mkdir($this->work . '/repo', 0o700, true);
        mkdir($this->work . '/upstream', 0o700, true);
        $this->git('repo', 'init', '--quiet', '--initial-branch=main');
        $this->git('upstream', 'init', '--quiet', '--initial-branch=main');
    }

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->work !== '') {
            $this->remove($this->work);
        }
    }

    public function testAllowedChangePasses(): void
    {
        $base = $this->commit('repo', ['src/Model/OpenFgaApi.php' => "<?php\n"]);
        $head = $this->commit('repo', ['src/Model/Added.php' => "<?php\n"]);

        [$code, $output] = $this->gate($base, $head);

        // The skill requires both of these lines, besides exit code 0.
        self::assertSame(0, $code, $output);
        self::assertSame("automerge scope: base={$base} head={$head}\nautomerge scope: OK (1 file(s))", $output);
    }

    public function testForbiddenFileFails(): void
    {
        $base = $this->commit('repo', ['composer.json' => "{}\n"]);
        $head = $this->commit('repo', ['composer.json' => "{\"a\":1}\n"]);

        [$code, $output] = $this->gate($base, $head);

        self::assertSame(1, $code, $output);
        self::assertStringContainsString('composer.json', $output);
    }

    public function testRenameOutOfTestsIsReportedAsADeletion(): void
    {
        $base = $this->commit('repo', ['tests/Unit/ATest.php' => "<?php\n// same\n"]);
        $this->git('repo', 'mv', 'tests/Unit/ATest.php', 'tests/Unit/BTest.php');
        $head = $this->commit('repo', []);

        [$code, $output] = $this->gate($base, $head);

        self::assertSame(1, $code, $output);
        self::assertStringContainsString('tests/Unit/ATest.php', $output);
    }

    public function testSymlinkFails(): void
    {
        $base = $this->commit('repo', ['README.md' => "x\n"]);
        mkdir($this->work . '/repo/src/Model', 0o700, true);
        symlink('../../composer.json', $this->work . '/repo/src/Model/Link.php');
        $head = $this->commit('repo', []);

        [$code, $output] = $this->gate($base, $head);

        self::assertSame(1, $code, $output);
        self::assertStringContainsString('src/Model/Link.php', $output);
    }

    public function testBaseMustBeAnAncestorOfHead(): void
    {
        $root = $this->commit('repo', ['README.md' => "x\n"]);
        $base = $this->commit('repo', ['README.md' => "main moved\n"]);
        $this->git('repo', 'switch', '--quiet', '--create', 'topic', $root);
        $head = $this->commit('repo', ['src/Model/A.php' => "<?php\n"]);

        [$code, $output] = $this->gate($base, $head);

        self::assertSame(1, $code, $output);
        self::assertStringContainsString('not an ancestor', $output);
    }

    public function testUnknownRevisionAndMissingArgumentsExitWithAnError(): void
    {
        $base = $this->commit('repo', ['README.md' => "x\n"]);

        self::assertSame(2, $this->gate($base, 'does-not-exist')[0]);
        self::assertSame(2, $this->gate($base, '--output=x')[0]);
        self::assertSame(2, $this->run_(['--bogus'])[0]);
    }

    public function testSpecChangeNeedsTheUpstreamRepository(): void
    {
        [$pin] = $this->upstreamPins();
        $base = $this->commit('repo', ['spec/openapi.json' => "{}\n", 'spec/SOURCE' => $this->pin($pin)]);
        $head = $this->commit('repo', ['spec/openapi.json' => "{\"v\":2}\n"]);

        [$code, $output] = $this->gate($base, $head);

        self::assertSame(1, $code, $output);
        self::assertStringContainsString('--upstream-repo', $output);
    }

    public function testSpecMatchingTheNewerPinPasses(): void
    {
        [$old, $new] = $this->upstreamPins();
        $base = $this->commit('repo', ['spec/openapi.json' => "{\"v\":1}\n", 'spec/SOURCE' => $this->pin($old)]);
        $head = $this->commit('repo', ['spec/openapi.json' => "{\"v\":2}\n", 'spec/SOURCE' => $this->pin($new)]);

        [$code, $output] = $this->gate($base, $head, true);

        self::assertSame(0, $code, $output);
    }

    public function testEditedSpecFails(): void
    {
        [$old, $new] = $this->upstreamPins();
        $base = $this->commit('repo', ['spec/openapi.json' => "{\"v\":1}\n", 'spec/SOURCE' => $this->pin($old)]);
        $head = $this->commit('repo', ['spec/openapi.json' => "{\"v\":3}\n", 'spec/SOURCE' => $this->pin($new)]);

        [$code, $output] = $this->gate($base, $head, true);

        self::assertSame(1, $code, $output);
        self::assertStringContainsString('does not match', $output);
    }

    public function testPinOutsideUpstreamMainFails(): void
    {
        [$old] = $this->upstreamPins();
        $this->git('upstream', 'switch', '--quiet', '--create', 'side');
        $side = $this->commit('upstream', [self::SPEC_PATH => "{\"v\":9}\n"]);
        $this->git('upstream', 'switch', '--quiet', 'main');
        $base = $this->commit('repo', ['spec/openapi.json' => "{\"v\":1}\n", 'spec/SOURCE' => $this->pin($old)]);
        $head = $this->commit('repo', ['spec/openapi.json' => "{\"v\":9}\n", 'spec/SOURCE' => $this->pin($side)]);

        [$code, $output] = $this->gate($base, $head, true);

        self::assertSame(1, $code, $output);
        self::assertStringContainsString('main', $output);
    }

    public function testPinCannotGoBackwards(): void
    {
        [$old, $new] = $this->upstreamPins();
        $base = $this->commit('repo', ['spec/openapi.json' => "{\"v\":2}\n", 'spec/SOURCE' => $this->pin($new)]);
        $head = $this->commit('repo', ['spec/openapi.json' => "{\"v\":1}\n", 'spec/SOURCE' => $this->pin($old)]);

        [$code, $output] = $this->gate($base, $head, true);

        self::assertSame(1, $code, $output);
        self::assertStringContainsString('older', $output);
    }

    public function testUpstreamIsCheckedEvenWhenSpecIsUntouched(): void
    {
        [$old] = $this->upstreamPins();
        $base = $this->commit('repo', ['spec/openapi.json' => "{\"edited\":true}\n", 'spec/SOURCE' => $this->pin($old)]);
        $head = $this->commit('repo', ['src/Model/A.php' => "<?php\n"]);

        self::assertSame(1, $this->gate($base, $head, true)[0]);
    }

    public function testUntrustedFileNamesCannotInjectOutputLines(): void
    {
        $base = $this->commit('repo', ['README.md' => "x\n"]);
        $head = $this->commit('repo', ["evil\n::error::injected" => "x\n"]);

        [$code, $output] = $this->gate($base, $head);

        self::assertSame(1, $code, $output);
        self::assertStringNotContainsString("\n::error", $output);
    }

    /**
     * @return array{string, string}
     */
    private function upstreamPins(): array
    {
        return [
            $this->commit('upstream', [self::SPEC_PATH => "{\"v\":1}\n"]),
            $this->commit('upstream', [self::SPEC_PATH => "{\"v\":2}\n"]),
        ];
    }

    private function pin(string $sha): string
    {
        return 'openfga/api@' . $sha . "\n";
    }

    /**
     * @param array<string, string> $files
     */
    private function commit(string $repository, array $files): string
    {
        foreach ($files as $path => $contents) {
            $full = $this->work . '/' . $repository . '/' . $path;
            if (!is_dir(dirname($full))) {
                mkdir(dirname($full), 0o700, true);
            }
            file_put_contents($full, $contents);
        }
        $this->git($repository, 'add', '--all');
        $this->git($repository, 'commit', '--quiet', '--allow-empty', '--message=test');

        return $this->git($repository, 'rev-parse', 'HEAD');
    }

    private function git(string $repository, string ...$arguments): string
    {
        $command = 'GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1 git -C ' . escapeshellarg($this->work . '/' . $repository)
            . ' -c user.name=test -c user.email=test@example.invalid -c commit.gpgsign=false -c core.hooksPath=/dev/null';
        foreach ($arguments as $argument) {
            $command .= ' ' . escapeshellarg($argument);
        }
        $output = [];
        exec($command . ' 2>&1', $output, $code);
        $text = $this->lines($output);
        self::assertSame(0, $code, $text);

        return $text;
    }

    /**
     * @return array{int, string}
     */
    private function gate(string $base, string $head, bool $withUpstream = false): array
    {
        $arguments = ['--repo', $this->work . '/repo', '--base', $base, '--head', $head];
        if ($withUpstream) {
            $arguments[] = '--upstream-repo';
            $arguments[] = $this->work . '/upstream';
        }

        return $this->run_($arguments);
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{int, string}
     */
    private function run_(array $arguments): array
    {
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/tools/check-automerge-scope.php');
        foreach ($arguments as $argument) {
            $command .= ' ' . escapeshellarg($argument);
        }
        $output = [];
        exec($command . ' 2>&1', $output, $code);

        return [$code, $this->lines($output)];
    }

    /**
     * @param array<array-key, mixed> $output
     */
    private function lines(array $output): string
    {
        return implode("\n", array_map(
            static fn(mixed $line): string => is_string($line) ? $line : '',
            $output,
        ));
    }

    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        $entries = scandir($path);
        foreach ($entries === false ? [] : $entries as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->remove($path . '/' . $entry);
            }
        }
        rmdir($path);
    }
}
