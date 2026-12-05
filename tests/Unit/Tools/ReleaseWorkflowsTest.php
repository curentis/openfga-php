<?php

declare(strict_types=1);

namespace Curentis\OpenFga\Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;

/**
 * Pins the security properties of the release automation that WorkflowPolicy does not cover.
 */
final class ReleaseWorkflowsTest extends TestCase
{
    public function testReleaseRefusesATagThatIsNotOnMainBeforeDoingAnythingElse(): void
    {
        $yaml = $this->workflow('release.yml');
        $guard = 'git merge-base --is-ancestor "$GITHUB_SHA" origin/main';

        self::assertStringContainsString('fetch-depth: 0', $yaml);
        self::assertStringContainsString($guard, $yaml);
        self::assertLessThan(strpos($yaml, 'composer install'), strpos($yaml, $guard));
        self::assertLessThan(strpos($yaml, 'gh release create'), strpos($yaml, $guard));
    }

    public function testComposerHasExactlyOneUpdater(): void
    {
        $dependabot = $this->read('.github/dependabot.yml');

        self::assertStringNotContainsString('package-ecosystem: composer', $dependabot);
        self::assertStringContainsString('package-ecosystem: github-actions', $dependabot);
    }

    /** CI relies on the lock holding Guzzle 7; a separate matrix cell covers Guzzle 8. */
    public function testWeeklyUpdateKeepsTheLockOnGuzzleSeven(): void
    {
        self::assertStringContainsString(
            "--with 'guzzlehttp/guzzle:^7.9'",
            $this->job('dependency-update.yml', 'resolve'),
        );
    }

    public function testTagIsOnlyCreatedForTheReleaseBotAfterTheReleaseChecks(): void
    {
        $verify = $this->job('tag-release.yml', 'verify');

        self::assertStringContainsString('RELEASE_BOT: curentis-release-bot[bot]', $this->workflow('tag-release.yml'));
        self::assertStringContainsString('.user.login == \"${RELEASE_BOT}\"', $verify);
        self::assertStringContainsString('.head.ref == \"${UPDATE_BRANCH}\"', $verify);
        self::assertStringContainsString('.head.repo.full_name == \"${GITHUB_REPOSITORY}\"', $verify);
        self::assertStringContainsString('.merge_commit_sha == \"${GITHUB_SHA}\"', $verify);
        // The verifier is taken from the parent commit, so the merge cannot rewrite its own check.
        self::assertStringContainsString('git cat-file blob "${GITHUB_SHA}^:tools/${file}"', $verify);
        self::assertStringContainsString('php "$trusted/release-automation.php" verify-merge "$GITHUB_SHA"', $verify);
        self::assertStringNotContainsString('php tools/release-automation.php', $verify);
        self::assertStringContainsString('php tools/check-release.php', $verify);
        self::assertStringContainsString('::warning::', $verify);
        self::assertStringContainsString('-f "sha=${GITHUB_SHA}"', $this->job('tag-release.yml', 'tag'));
    }

    /** A pull request from any other App would merge and then never be tagged. */
    public function testOpeningThePullRequestRequiresTheReleaseBot(): void
    {
        self::assertStringContainsString(
            '"${APP_SLUG}[bot]" != "curentis-release-bot[bot]"',
            $this->job('dependency-update.yml', 'open-pr'),
        );
    }

    public function testJobsHoldingTheAppKeyRunNoRepositoryOrPackageCode(): void
    {
        foreach (['dependency-update.yml' => 'open-pr', 'tag-release.yml' => 'tag'] as $file => $name) {
            $job = $this->job($file, $name);

            self::assertStringContainsString('environment: release-automation', $job, $file);
            self::assertDoesNotMatchRegularExpression('/^\s*(?:run:\s*)?(?:php|composer|bash)\s/m', $job, $file);
            self::assertStringNotContainsString('setup-php', $job, $file);
            self::assertStringNotContainsString('tools/', $job, $file);
        }
    }

    public function testJobsRunningPackageCodeGetNoSecretsAndNoWriteAccess(): void
    {
        $verify = $this->job('dependency-update.yml', 'verify');

        self::assertStringContainsString('composer check', $verify);
        self::assertStringNotContainsString('secrets.', $verify);
        self::assertStringNotContainsString(': write', $verify);
        self::assertStringNotContainsString('environment:', $verify);
    }

    public function testRunBlocksTakeValuesFromTheEnvironmentOnly(): void
    {
        foreach (['dependency-update.yml', 'tag-release.yml', 'release.yml'] as $file) {
            $inRun = null;
            foreach (explode("\n", $this->workflow($file)) as $line) {
                $indent = strlen($line) - strlen(ltrim($line));
                if ($inRun !== null && trim($line) !== '' && $indent <= $inRun) {
                    $inRun = null;
                }
                if (preg_match('/^(\s*(?:- )?)run:/', $line, $match) === 1) {
                    $inRun = strlen($match[1]);
                }
                if ($inRun !== null) {
                    self::assertStringNotContainsString('${{', $line, $file);
                }
            }
        }
    }

    private function job(string $file, string $name): string
    {
        $pattern = '/^  ' . preg_quote($name, '/') . ':\n(?:(?: {4,}.*)?\n)+/m';
        self::assertSame(1, preg_match($pattern, $this->workflow($file), $match), "{$file}: job {$name}");

        return $match[0];
    }

    private function workflow(string $file): string
    {
        return $this->read('.github/workflows/' . $file);
    }

    private function read(string $path): string
    {
        $contents = @file_get_contents(dirname(__DIR__, 3) . '/' . $path);
        self::assertIsString($contents, "{$path} is missing");

        return $contents;
    }
}
