<?php

declare(strict_types=1);

namespace Curentis\OpenFga\Tests\Unit\Tools;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs the shell of tag-release.yml steps as written, with a stand-in `gh` that answers
 * from fixtures. Nothing leaves the machine.
 */
final class TagReleaseStepsTest extends TestCase
{
    private const BOT = 'curentis-release-bot[bot]';

    private const SHA = '1111111111111111111111111111111111111111';

    private const GH = <<<'BASH'
        #!/usr/bin/env bash
        # usage: gh api <path> [--jq <filter>] [-H <header>] [-f <field>] [--silent]
        path="$2"
        filter=""
        post=""
        shift 2
        while (($#)); do
            case "$1" in
                --jq) filter="$2"; shift ;;
                -H) shift ;;
                -f) post="$post $2"; shift ;;
            esac
            shift
        done
        if [[ -n "$post" ]]; then
            echo "$path$post" >> "$FIXTURES/posted"
            exit 0
        fi
        case "$path" in
            */pulls/*/commits*) file="$FIXTURES/commits.json" ;;
            */commits/*/pulls) file="$FIXTURES/pulls.json" ;;
            */contents/src/Version.php*) cat "$FIXTURES/Version.php"; exit ;;
            *) echo "unexpected call: $path" >&2; exit 1 ;;
        esac
        jq -r "$filter" "$file"
        BASH;

    private string $root = '';

    #[\Override]
    protected function setUp(): void
    {
        exec('command -v jq', $output, $status);
        if ($status !== 0) {
            self::markTestSkipped('jq is needed to evaluate the workflow filters.');
        }

        $this->root = sys_get_temp_dir() . '/openfga-steps-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/bin', 0o700, true);
        mkdir($this->root . '/repo/src', 0o700, true);
        $this->write('bin/gh', self::GH . "\n");
        // The workflow waits for GitHub to link a commit to its pull request.
        $this->write('bin/sleep', "#!/usr/bin/env bash\n");
        chmod($this->root . '/bin/gh', 0o700);
        chmod($this->root . '/bin/sleep', 0o700);
    }

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->root !== '') {
            exec('rm -rf ' . escapeshellarg($this->root));
        }
    }

    public function testAcceptsTheBotsSingleCommit(): void
    {
        $this->json('commits.json', [self::commit(self::BOT, self::BOT)]);

        [$status, $output] = $this->runStep('Require a single commit by the release bot', ['NUMBER' => '7']);

        self::assertSame(0, $status, $output);
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>}>
     */
    public static function foreignCommits(): iterable
    {
        yield 'no commits' => [[]];
        yield 'a second commit' => [[self::commit(self::BOT, self::BOT), self::commit(self::BOT, self::BOT)]];
        yield 'other author' => [[self::commit('someone', self::BOT)]];
        yield 'other committer' => [[self::commit(self::BOT, 'web-flow')]];
        yield 'author GitHub cannot match' => [[self::commit(null, self::BOT)]];
    }

    /**
     * @param list<array<string, mixed>> $commits
     */
    #[DataProvider('foreignCommits')]
    public function testRefusesAnyOtherCommits(array $commits): void
    {
        $this->json('commits.json', $commits);

        [$status, $output] = $this->runStep('Require a single commit by the release bot', ['NUMBER' => '7']);

        self::assertSame(1, $status, $output);
        self::assertStringContainsString('::error::', $output);
    }

    public function testRecognisesTheBotsMergedPullRequest(): void
    {
        $this->repository(versionChanged: true);
        $this->json('pulls.json', [self::pull()]);

        [$status, $output] = $this->runStep('Was this the automated dependency pull request?');

        self::assertSame(0, $status, $output);
        self::assertSame("automated=true\nnumber=7\n", $this->read('github-output'));
    }

    public function testIgnoresAnotherMergeThatLeavesTheVersionAlone(): void
    {
        $this->repository(versionChanged: false);
        $this->json('pulls.json', [self::pull(login: 'someone')]);

        [$status, $output] = $this->runStep('Was this the automated dependency pull request?');

        self::assertSame(0, $status, $output);
        self::assertSame('', $this->read('github-output'));
    }

    public function testFailsWhenTheVersionChangedInAMergeThatIsNotTheBots(): void
    {
        $this->repository(versionChanged: true);
        $this->json('pulls.json', [self::pull(login: 'someone')]);

        [$status, $output] = $this->runStep('Was this the automated dependency pull request?');

        self::assertSame(1, $status, $output);
        self::assertStringContainsString('::error::', $output);
    }

    public function testCreatesTheTagWhenTheMergedVersionMatches(): void
    {
        $this->write('Version.php', self::versionFile('1.0.1'));

        [$status, $output] = $this->runStep('Create the tag', ['APP_SLUG' => 'curentis-release-bot', 'TAG' => 'v1.0.1']);

        self::assertSame(0, $status, $output);
        self::assertSame(
            'repos/example/sdk/git/refs ref=refs/tags/v1.0.1 sha=' . self::SHA . "\n",
            $this->read('posted'),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedTags(): iterable
    {
        $bot = 'curentis-release-bot';
        yield 'other version' => [$bot, self::versionFile('1.0.0')];
        yield 'no constant' => [$bot, "<?php\n"];
        yield 'two constants' => [$bot, self::versionFile('1.0.1') . self::versionFile('1.0.1')];
        yield 'other App' => ['another-app', self::versionFile('1.0.1')];
    }

    #[DataProvider('refusedTags')]
    public function testCreatesNoTagOtherwise(string $slug, string $versionFile): void
    {
        $this->write('Version.php', $versionFile);

        [$status, $output] = $this->runStep('Create the tag', ['APP_SLUG' => $slug, 'TAG' => 'v1.0.1']);

        self::assertSame(1, $status, $output);
        self::assertSame('', $this->read('posted'));
    }

    /**
     * @return array<string, mixed>
     */
    private static function commit(?string $author, ?string $committer): array
    {
        return [
            'author' => $author === null ? null : ['login' => $author],
            'committer' => $committer === null ? null : ['login' => $committer],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function pull(string $login = self::BOT): array
    {
        return [
            'number' => 7,
            'merged_at' => '2026-12-07T00:00:00Z',
            'merge_commit_sha' => self::SHA,
            'base' => ['ref' => 'main'],
            'head' => ['ref' => 'chore/auto-dependency-update', 'repo' => ['full_name' => 'example/sdk']],
            'user' => ['login' => $login, 'type' => 'Bot'],
        ];
    }

    private static function versionFile(string $version): string
    {
        return "<?php\n\nfinal class Version\n{\n    public const string VERSION = '{$version}';\n}\n";
    }

    /**
     * A two-commit repository whose HEAD stands in for the merge commit.
     */
    private function repository(bool $versionChanged): void
    {
        $this->write('repo/src/Version.php', self::versionFile('1.0.0'));
        $this->git('init -q -b main');
        $this->git('add -A');
        $this->git('commit -q -m one');
        $this->write('repo/composer.lock', "lock\n");
        if ($versionChanged) {
            $this->write('repo/src/Version.php', self::versionFile('1.0.1'));
        }
        $this->git('add -A');
        $this->git('commit -q -m two');
    }

    private function git(string $arguments): void
    {
        [$status, $output] = $this->execute('git ' . $arguments, []);
        self::assertSame(0, $status, $output);
    }

    /**
     * @param array<string, string> $environment
     *
     * @return array{int, string}
     */
    private function runStep(string $name, array $environment = []): array
    {
        $script = $this->stepScript($name);
        // The stand-in commit hash does not exist; git commands in the step look at HEAD instead.
        $script = str_replace(['"${GITHUB_SHA}^" "$GITHUB_SHA"'], ['HEAD^ HEAD'], $script);
        $this->write('step.sh', $script);
        $this->write('posted', '');
        $this->write('github-output', '');

        return $this->execute('bash -e ' . escapeshellarg($this->root . '/step.sh'), $environment + [
            'FIXTURES' => $this->root,
            'GH_TOKEN' => 'not-a-token',
            'GITHUB_OUTPUT' => $this->root . '/github-output',
            'GITHUB_REPOSITORY' => 'example/sdk',
            'GITHUB_SHA' => self::SHA,
            'RELEASE_BOT' => self::BOT,
            'UPDATE_BRANCH' => 'chore/auto-dependency-update',
        ]);
    }

    private function stepScript(string $name): string
    {
        $workflow = (string) file_get_contents(dirname(__DIR__, 3) . '/.github/workflows/tag-release.yml');
        $pattern = '/- name: ' . preg_quote($name, '/') . '\n(?:        .*\n)*?        run: \|\n((?:(?: {10}.*)?\n)+)/';
        self::assertSame(1, preg_match($pattern, $workflow, $match), "tag-release.yml has no run step '{$name}'");

        return (string) preg_replace('/^ {10}/m', '', $match[1]);
    }

    /**
     * @param array<string, string> $environment
     *
     * @return array{int, string}
     */
    private function execute(string $command, array $environment): array
    {
        $process = proc_open(
            $command . ' 2>&1',
            [1 => ['pipe', 'w']],
            $pipes,
            $this->root . '/repo',
            $environment + [
                'PATH' => $this->root . '/bin:' . (string) getenv('PATH'),
                'HOME' => $this->root,
                'GIT_CONFIG_GLOBAL' => '/dev/null',
                'GIT_CONFIG_SYSTEM' => '/dev/null',
                'GIT_AUTHOR_NAME' => 'test',
                'GIT_AUTHOR_EMAIL' => 'test@example.invalid',
                'GIT_COMMITTER_NAME' => 'test',
                'GIT_COMMITTER_EMAIL' => 'test@example.invalid',
            ],
        );
        self::assertIsResource($process);
        $output = $this->readPipe($pipes, 1);

        return [proc_close($process), $output];
    }

    private function readPipe(mixed $pipes, int $descriptor): string
    {
        $pipe = is_array($pipes) ? ($pipes[$descriptor] ?? null) : null;
        self::assertIsResource($pipe);

        return (string) stream_get_contents($pipe);
    }

    /**
     * @param list<array<string, mixed>> $data
     */
    private function json(string $path, array $data): void
    {
        $this->write($path, json_encode($data, JSON_THROW_ON_ERROR));
    }

    private function write(string $path, string $contents): void
    {
        file_put_contents($this->root . '/' . $path, $contents);
    }

    private function read(string $path): string
    {
        return (string) file_get_contents($this->root . '/' . $path);
    }
}
