<?php

declare(strict_types=1);

namespace Curentis\OpenFga\Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;

final class AutomationGuardWorkflowTest extends TestCase
{
    /**
     * The weekly dependency pull request has auto-merge on and changes files the API sync may not, so it
     * is skipped. Every condition of that exemption is needed: a branch name alone can be copied by a fork.
     */
    public function testOnlyTheReleaseBotsOwnDependencyPullRequestIsExemptFromTheAutoMergeCheck(): void
    {
        $workflow = (string) file_get_contents(dirname(__DIR__, 3) . '/.github/workflows/automation-guard.yml');
        self::assertSame(1, preg_match('/^      GUARDED: >-\n((?:        .*\n)+)/m', $workflow, $match));

        self::assertSame(
            '${{ startsWith(github.head_ref, \'feat/openfga-api-sync-\') || '
            . '(github.event.pull_request.auto_merge != null && !( '
            . 'github.head_ref == \'chore/auto-dependency-update\' && '
            . 'github.event.pull_request.head.repo.full_name == github.repository && '
            . 'github.event.pull_request.user.login == \'curentis-release-bot[bot]\' && '
            . 'github.actor == \'curentis-release-bot[bot]\')) }}',
            implode(' ', array_map('trim', explode("\n", trim($match[1])))),
        );
    }
}
