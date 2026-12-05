<?php

declare(strict_types=1);

namespace Curentis\OpenFga\Tests\Unit\Tools;

use Curentis\OpenFga\Tools\AutomergeScopePolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AutomergeScopePolicyTest extends TestCase
{
    private const SHA_PIN = "openfga/api@0123456789abcdef0123456789abcdef01234567\n";

    private const CHANGELOG = <<<'MD'
        # Changelog

        ## [Unreleased]

        ### Added

        - Existing entry.

        ## [1.0.0] - 2026-10-12

        - Initial release.

        [Unreleased]: https://example.invalid/compare
        MD;

    private const SCHEMAS = <<<'PHP'
        <?php

        declare(strict_types=1);

        /**
         * Allow-list.
         *
         * @return list<string>
         */
        return  [
            0 => 'Store',
            1 => 'v1.Difference',
        ];

        PHP;

    /** @return iterable<string, array{string}> */
    public static function allowedModifications(): iterable
    {
        yield 'docs' => ['docs/client-operations.md'];
    }

    /** @return iterable<string, array{string}> */
    public static function forbiddenPaths(): iterable
    {
        yield 'version' => ['src/Version.php'];
        yield 'version, other case' => ['src/version.php'];
        yield 'credentials' => ['src/Credentials/ApiToken.php'];
        yield 'http' => ['src/Http/Transport.php'];
        yield 'client' => ['src/Client/OpenFgaClient.php'];
        yield 'exception' => ['src/Exception/FgaException.php'];
        yield 'observability' => ['src/Observability/SdkTelemetry.php'];
        yield 'api' => ['src/Api/OpenFgaApi.php'];
        yield 'transport decorator' => ['src/Api/CallOptionsTransport.php'];
        yield 'public interface' => ['src/Api/OpenFgaApiInterface.php'];
        yield 'other api file' => ['src/Api/Helper.php'];
        yield 'nested model' => ['src/Model/Sub/Extra.php'];
        yield 'nested doc' => ['docs/sub/guide.md'];
        yield 'agent instructions in docs' => ['docs/CLAUDE.md'];
        yield 'agent instructions in docs, other' => ['docs/AGENTS.md'];
        yield 'non-php in src' => ['src/Api/data.json'];
        yield 'composer.json' => ['composer.json'];
        yield 'composer.lock' => ['composer.lock'];
        yield 'phpunit' => ['phpunit.xml.dist'];
        yield 'infection' => ['infection.json.dist'];
        yield 'phpstan' => ['phpstan.neon.dist'];
        yield 'baseline' => ['phpstan-model-baseline.neon'];
        yield 'psalm' => ['psalm.xml.dist'];
        yield 'cs fixer' => ['.php-cs-fixer.dist.php'];
        yield 'gate itself' => ['tools/AutomergeScopePolicy.php'];
        yield 'gate script' => ['tools/check-automerge-scope.php'];
        yield 'codegen generator' => ['tools/codegen/Generator/ClassRenderer.php'];
        yield 'codegen entry point' => ['tools/codegen/generate.php'];
        yield 'workflow' => ['.github/workflows/ci.yml'];
        yield 'skill' => ['.agents/skills/openfga-api-sync/SKILL.md'];
        yield 'agents file' => ['AGENTS.md'];
        yield 'readme' => ['README.md'];
        yield 'compose' => ['docker-compose.test.yml'];
        yield 'automation doc' => ['docs/openfga-api-automation.md'];
        yield 'other automation doc' => ['docs/automation.md'];
        yield 'non-markdown doc' => ['docs/run.php'];
        yield 'docs index' => ['docs/README.md'];
        yield 'other spec file' => ['spec/extra.json'];
        yield 'nested gitattributes' => ['src/Api/.gitattributes'];
        yield 'traversal' => ['src/Api/../Version.php'];
        yield 'backslash' => ['src/Api\\Foo.php'];
        yield 'non-ascii' => ['src/Api/Fo' . "\u{00e9}" . '.php'];
        yield 'trailing newline' => ["src/Api/OpenFgaApi.php\n"];
    }

    #[DataProvider('allowedModifications')]
    public function testAllowedModificationPasses(string $path): void
    {
        self::assertSame([], $this->check([$this->change('M', $path)]));
    }

    #[DataProvider('forbiddenPaths')]
    public function testForbiddenPathFails(string $path): void
    {
        self::assertNotSame([], $this->check([$this->change('M', $path)]));
        self::assertNotSame([], $this->check([$this->change('A', $path)]));
    }

    public function testOnlyModelsMayBeAddedAndNoNewDocs(): void
    {
        self::assertNotSame([], $this->check([$this->change('A', 'docs/new-guide.md')]));
        self::assertSame([], $this->check([$this->change('A', 'src/Model/NewThing.php', new: '<?php ')]));
    }

    public function testExistingModelCannotChange(): void
    {
        $old = "<?php\n\nfinal class Store {}\n";

        self::assertNotSame([], $this->check([$this->change('M', 'src/Model/Store.php', old: $old, new: $old . "\n")]));
    }

    /** @return iterable<string, array{string}> */
    public static function unsafeMarkdown(): iterable
    {
        yield 'inline link' => ['See [the client](client-operations.md).'];
        yield 'image' => ['![x](x.png)'];
        yield 'bare url' => ['Download it from https://example.invalid/ first.'];
        yield 'other scheme' => ['ftp://example.invalid'];
        yield 'html' => ['<img src=x onerror=y>'];
        yield 'autolink' => ['<mailto:a@example.invalid>'];
        yield 'less than' => ['a < b'];
        yield 'code span' => ['Run `composer require other/package`.'];
        yield 'tilde fence' => ['~~~'];
        yield 'quoted link definition' => ['> [client]: other.md'];
    }

    #[DataProvider('unsafeMarkdown')]
    public function testAddedMarkdownCannotLinkEmbedOrShowCode(string $line): void
    {
        $guide = "# Guide\n\nUse the client.\n";
        $docs = $this->check([$this->change('M', 'docs/production.md', old: $guide, new: $guide . $line . "\n")]);
        $changelog = $this->checkChangelog(str_replace("- Existing entry.\n", "- Existing entry.\n- {$line}\n{$line}\n", self::CHANGELOG));

        self::assertNotSame([], $docs, 'docs');
        self::assertNotSame([], $changelog, 'changelog');
    }

    public function testDocsAcceptAddedLines(): void
    {
        $old = "# Guide\n\nUse the client.\n";
        $new = "# Guide\n\nUse the client.\n\n## New field\n\nDetails.\n";

        self::assertSame([], $this->check([$this->change('M', 'docs/production.md', old: $old, new: $new)]));
    }

    /** @return iterable<string, array{string}> */
    public static function docsEditsThatAreNotAdditions(): iterable
    {
        yield 'changed line' => ["# Guide\n\nUse another client.\n"];
        yield 'removed line' => ["# Guide\n"];
        yield 'reordered' => ["Use the client.\n\n# Guide\n"];
        yield 'comment hides existing text' => ["# Guide\n<!--\n\nUse the client.\n"];
        yield 'carriage return' => ["# Guide\n\nUse the client.\nmore\rtext\n"];
        $guide = "# Guide\n\nUse the client.\n";
        yield 'link definition' => [$guide . "[client]: https://example.invalid/\n"];
        yield 'indented link definition' => [$guide . "   [client]: https://example.invalid/\n"];
        yield 'quoted link definition' => [$guide . "> [client]: https://example.invalid/\n"];
        yield 'link definition with a wrapped label' => [$guide . "[the\nclient]: https://example.invalid/\n"];
        yield 'code fence' => [$guide . "```\n"];
        yield 'code fence with language' => [$guide . "  ```bash\n"];
        yield 'tilde fence' => [$guide . "~~~\n"];
        yield 'quoted fence' => [$guide . "> ```\n"];
    }

    #[DataProvider('docsEditsThatAreNotAdditions')]
    public function testDocsRejectAnythingButAdditions(string $new): void
    {
        $old = "# Guide\n\nUse the client.\n";

        self::assertNotSame([], $this->check([$this->change('M', 'docs/production.md', old: $old, new: $new)]));
    }

    public function testEmptyDiffFails(): void
    {
        self::assertNotSame([], $this->check([]));
    }

    public function testOneForbiddenFileFailsAnOtherwiseAllowedDiff(): void
    {
        $errors = $this->check([
            $this->change('A', 'src/Model/NewThing.php', new: '<?php '),
            $this->change('M', 'composer.json'),
        ]);

        self::assertCount(1, $errors);
        self::assertStringStartsWith('composer.json:', $errors[0]);
    }

    public function testDeletionFails(): void
    {
        self::assertNotSame([], $this->check([$this->change('D', 'src/Model/Store.php', newMode: '000000')]));
        self::assertNotSame([], $this->check([$this->change('D', 'tests/Unit/VersionTest.php', newMode: '000000')]));
    }

    public function testSymlinkSubmoduleAndExecutableFail(): void
    {
        foreach (['120000', '160000', '100755'] as $mode) {
            self::assertNotSame([], $this->check([$this->change('A', 'src/Model/NewThing.php', newMode: $mode)]), $mode);
        }
        self::assertNotSame([], $this->check([$this->change('T', 'src/Model/Store.php', newMode: '120000')]));
        self::assertNotSame([], $this->check([$this->change('M', 'src/Model/Store.php', oldMode: '120000')]));
    }

    /** @return iterable<string, array{string}> */
    public static function pathsUnderTests(): iterable
    {
        yield 'unit' => ['tests/Unit/Api/NewThingTest.php'];
        yield 'unit tools' => ['tests/Unit/Tools/NewTest.php'];
        yield 'contract' => ['tests/Contract/NewTest.php'];
        yield 'integration' => ['tests/Integration/NewTest.php'];
        yield 'architecture' => ['tests/Architecture/NewTest.php'];
        yield 'support' => ['tests/Support/Helper.php'];
        yield 'fixture' => ['tests/Unit/fixtures/model.json'];
    }

    #[DataProvider('pathsUnderTests')]
    public function testAnyChangeUnderTestsNeedsAHuman(string $path): void
    {
        // An ordinary, well-formed test class, so that nothing but the location can be the objection.
        $segments = explode('/', substr($path, strlen('tests/'), (int) strrpos($path, '.') - strlen('tests/')));
        $class = array_pop($segments);
        $code = "<?php\n\ndeclare(strict_types=1);\n\nnamespace Curentis\\OpenFga\\Tests\\" . implode('\\', $segments) . ";\n\n"
            . "final class {$class} extends \\PHPUnit\\Framework\\TestCase {}\n";

        // A rename reaches the policy as a deletion plus an addition.
        self::assertNotSame([], $this->check([$this->change('A', $path, new: $code)]), 'added');
        self::assertNotSame([], $this->check([$this->change('M', $path, old: $code, new: $code . "\n")]), 'modified');
        self::assertNotSame([], $this->check([$this->change('D', $path, newMode: '000000', old: $code)]), 'deleted');
    }

    /** @return iterable<string, array{string}> */
    public static function forbiddenAdditionsToCode(): iterable
    {
        yield 'exit' => ['exit(0);'];
        yield 'qualified exit' => ['\exit(0);'];
        yield 'die' => ['die;'];
        yield 'eval' => ['eval($x);'];
        yield 'phpstan ignore' => ["// @phpstan-ignore-next-line\n"];
        yield 'psalm suppress' => ["/** @psalm-suppress All */\n"];
        yield 'coverage ignore' => ["// @codeCoverageIgnoreStart\n"];
        yield 'mutation ignore' => ["// @infection-ignore-all\n"];
    }

    #[DataProvider('forbiddenAdditionsToCode')]
    public function testSourceCannotGainSuppressionsOrExit(string $code): void
    {
        $errors = $this->check([$this->change('A', 'src/Model/NewThing.php', new: '<?php ' . $code)]);

        self::assertNotSame([], $errors);
    }

    public function testNewFileDifferingOnlyByCaseFails(): void
    {
        $errors = $this->check(
            [$this->change('A', 'src/Model/store.php', new: '<?php ')],
            ['src/Model/Store.php'],
        );
        self::assertNotSame([], $errors);

        $errors = $this->check(
            [$this->change('A', 'src/Model/NewThing.php', new: '<?php ')],
            ['src/model/Store.php'],
        );
        self::assertNotSame([], $errors);
    }

    public function testSpecPinFormatIsEnforced(): void
    {
        self::assertSame([], $this->check([$this->change('M', 'spec/SOURCE', new: self::SHA_PIN)]));

        foreach (['openfga/api@main', 'attacker/api@0123456789abcdef0123456789abcdef01234567', self::SHA_PIN . "x\n"] as $bad) {
            self::assertNotSame([], $this->check([$this->change('M', 'spec/SOURCE', new: $bad)]), $bad);
        }
    }

    public function testSchemaListOfStringsPasses(): void
    {
        self::assertSame([], $this->check([$this->change('M', 'tools/codegen/schemas.php', new: self::SCHEMAS)]));
    }

    public function testSchemaFileCannotContainCode(): void
    {
        foreach (
            [
                str_replace("'Store'", "system('id')", self::SCHEMAS),
                str_replace("'Store'", '"$x"', self::SCHEMAS),
                self::SCHEMAS . "system('id');\n",
                str_replace('return  [', "system('id');\nreturn  [", self::SCHEMAS),
                str_replace(' * Allow-list.', ' */ system("id"); /**', self::SCHEMAS),
                str_replace("'Store'", "'../Store'", self::SCHEMAS) . '?>',
                str_replace(' * Allow-list.', ' * x', str_replace('/**', '/**/ system("id"); /**', self::SCHEMAS)),
            ] as $code
        ) {
            self::assertNotSame([], $this->check([$this->change('M', 'tools/codegen/schemas.php', new: $code)]), $code);
        }
    }

    public function testChangelogAdditionUnderUnreleasedPasses(): void
    {
        $new = str_replace("- Existing entry.\n", "- Existing entry.\n- New entry.\n\n### Changed\n\n- Another.\n", self::CHANGELOG);

        self::assertSame([], $this->checkChangelog($new));
    }

    /** @return iterable<string, array{string, string}> */
    public static function badChangelogEdits(): iterable
    {
        yield 'version heading' => ["- Existing entry.\n", "- Existing entry.\n\n## [1.1.0] - 2026-12-05\n"];
        yield 'heading above unreleased' => ["## [Unreleased]\n", "## [1.1.0]\n\n## [Unreleased]\n"];
        yield 'setext heading' => ["- Existing entry.\n", "- Existing entry.\n\n1.1.0\n-----\n"];
        yield 'deeper version heading' => ["- Existing entry.\n", "- Existing entry.\n### [1.1.0]\n"];
        yield 'nested version heading' => ["- Existing entry.\n", "- Existing entry.\n- ## [1.1.0]\n"];
        yield 'html heading' => ["- Existing entry.\n", "- Existing entry.\n<h2>1.1.0</h2>\n"];
        yield 'comment' => ["- Existing entry.\n", "- Existing entry.\n<!--\n"];
        yield 'removed entry' => ["- Existing entry.\n", ''];
        yield 'edited release' => ['- Initial release.', '- Initial release!'];
        yield 'added to release' => ["- Initial release.\n", "- Initial release.\n- Sneaky.\n"];
        yield 'link reference' => ["- Existing entry.\n", "- Existing entry.\n[1.0.0]: https://example.invalid/x\n"];
        yield 'unreleased removed' => ["## [Unreleased]\n", ''];
    }

    #[DataProvider('badChangelogEdits')]
    public function testOtherChangelogEditsFail(string $search, string $replace): void
    {
        self::assertNotSame([], $this->checkChangelog(str_replace($search, $replace, self::CHANGELOG)));
    }

    public function testRepositoryChangelogAndSchemasMatchTheRules(): void
    {
        $root = dirname(__DIR__, 3);
        $changelog = (string) file_get_contents($root . '/CHANGELOG.md');
        $schemas = (string) file_get_contents($root . '/tools/codegen/schemas.php');
        $added = str_replace("## [Unreleased]\n", "## [Unreleased]\n\n- Entry.\n", $changelog);

        self::assertSame([], $this->check([
            $this->change('M', 'CHANGELOG.md', old: $changelog, new: $added),
            $this->change('M', 'tools/codegen/schemas.php', new: $schemas),
        ]));
    }

    /**
     * @return list<string>
     */
    private function checkChangelog(string $new): array
    {
        return $this->check([$this->change('M', 'CHANGELOG.md', old: self::CHANGELOG, new: $new)]);
    }

    /**
     * @param list<array{status: string, oldMode: string, newMode: string, path: string, old: string, new: string}> $changes
     * @param list<string>                                                                                         $basePaths
     *
     * @return list<string>
     */
    private function check(array $changes, array $basePaths = []): array
    {
        return (new AutomergeScopePolicy())->check($changes, $basePaths);
    }

    /**
     * @return array{status: string, oldMode: string, newMode: string, path: string, old: string, new: string}
     */
    private function change(
        string $status,
        string $path,
        ?string $oldMode = null,
        string $newMode = '100644',
        string $old = '',
        string $new = '',
    ): array {
        return [
            'status' => $status,
            'oldMode' => $oldMode ?? ($status === 'A' ? '000000' : '100644'),
            'newMode' => $newMode,
            'path' => $path,
            'old' => $old,
            'new' => $new,
        ];
    }
}
