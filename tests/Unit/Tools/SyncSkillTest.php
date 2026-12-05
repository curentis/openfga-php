<?php

declare(strict_types=1);

namespace Curentis\OpenFga\Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;

/**
 * Text checks on the commands in the OpenFGA API sync skill, which an agent copies into a shell.
 */
final class SyncSkillTest extends TestCase
{
    public function testVariablesBeforeAColonAreBraced(): void
    {
        // zsh reads "$VAR:t..." as a modifier on VAR, silently changing the value or failing.
        preg_match_all('/\$[A-Za-z_][A-Za-z0-9_]*:\S*/', $this->skill(), $matches);

        self::assertSame([], $matches[0]);
    }

    public function testNoCommandMergesOrArmsAutoMerge(): void
    {
        preg_match_all('/^ *```bash$(.*?)^ *```$/ms', $this->skill(), $blocks);
        self::assertNotSame([], $blocks[1]);

        self::assertDoesNotMatchRegularExpression('/\bpr\s+merge\b|--auto\b|enablePullRequestAutoMerge/', implode("\n", $blocks[1]));
    }

    private function skill(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/.agents/skills/openfga-api-sync/SKILL.md');
    }
}
