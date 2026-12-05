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
        yield 'model' => ['src/Model/Store.php'];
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

    /** @return iterable<string, array{string}> */
    public static function selfContainedViolations(): iterable
    {
        $head = "<?php\ndeclare(strict_types=1);\nnamespace Curentis\\OpenFga\\Tests\\Unit;\n";
        $class = "final class NewTest extends \\PHPUnit\\Framework\\TestCase {}\n";
        $body = static fn(string $code): string => str_replace('{}', '{ function t(): void { ' . $code . ' } }', $class);

        yield 'other namespace' => [str_replace('Tests\\Unit', 'Http', $head) . $class];
        yield 'namespace block' => [$head . "namespace Curentis\\OpenFga\\Http { function f() {} }\n" . $class];
        yield 'top level function' => [$head . "function file_get_contents() {}\n" . $class];
        yield 'top level statement' => [$head . "putenv('A=1');\n" . $class];
        yield 'second class' => [$head . $class . "class Other {}\n"];
        yield 'statement after class' => [$head . $class . "putenv('A=1');\n"];
        yield 'closing tag' => [$head . $class . "?>\ntext\n"];
        yield 'other class name' => [$head . str_replace('NewTest', 'OtherTest', $class)];
        yield 'aliased attributes' => [$head . "use PHPUnit\\Framework\\Attributes as A;\n" . $class];
        yield 'aliased framework' => [$head . "use PHPUnit\\Framework as F;\n" . $class];
        yield 'imported skip exception' => [$head . "use PHPUnit\\Framework\\SkippedWithMessageException;\n" . $class];
        yield 'thrown skip exception' => [$head . $body('throw new \\PHPUnit\\Framework\\SkippedWithMessageException();')];
        yield 'qualified exit' => [$head . $body('\\exit(0);')];
        yield 'code hidden by a brace inside a string' => [$head . $body('$s = "$a}";') . "function file_get_contents() {}\n"];
    }

    #[DataProvider('selfContainedViolations')]
    public function testNewTestFileMustBeASingleSelfContainedTestClass(string $code): void
    {
        self::assertNotSame([], $this->check([$this->change('A', 'tests/Unit/NewTest.php', new: $code)]));
    }

    public function testOrdinaryNewTestClassPasses(): void
    {
        $code = <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Curentis\OpenFga\Tests\Unit\Api;

            use Curentis\OpenFga\Model\Store;
            use PHPUnit\Framework\Attributes\DataProvider;
            use PHPUnit\Framework\TestCase;

            /** Docblock. */
            final class NewThingTest extends TestCase
            {
                public static function rows(): array
                {
                    return [["x"]];
                }

                #[DataProvider('rows')]
                public function testThing(string $a): void
                {
                    self::assertSame($a, "{$a}");
                    self::assertSame($a . '}', "$a}");                }
            }

            PHP;

        self::assertSame([], $this->check([$this->change('A', 'tests/Unit/Api/NewThingTest.php', new: $code)]));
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

    // B5
    public function testNewTestClassMayDeclareWhatItCovers(): void
    {
        $head = "<?php\ndeclare(strict_types=1);\nnamespace Curentis\\OpenFga\\Tests\\Unit;\n"
            . "use Curentis\\OpenFga\\Model\\Store;\nuse Curentis\\OpenFga\\Model\\User;\n"
            . "use PHPUnit\\Framework\\Attributes\\CoversClass;\nuse PHPUnit\\Framework\\TestCase;\n";
        $code = $head . "#[CoversClass(Store::class)]\n#[CoversClass(User::class)]\nfinal class NewTest extends TestCase {}\n";

        self::assertSame([], $this->check([$this->change('A', 'tests/Unit/NewTest.php', new: $code)]));

        foreach (['#[Other(Store::class)]', '#[CoversClass(f())]', '#[CoversClass(Store::class), Other]'] as $attribute) {
            $code = $head . $attribute . "\nfinal class NewTest extends TestCase {}\n";
            self::assertNotSame([], $this->check([$this->change('A', 'tests/Unit/NewTest.php', new: $code)]), $attribute);
        }
    }

    /** @return iterable<string, array{string, string}> class-level attributes, class body */
    public static function forbiddenAttributes(): iterable
    {
        $method = static fn(string $attribute): string => $attribute . ' public function testIt(): void {}';

        yield 'qualified group on a method' => ['', $method('#[\PHPUnit\Framework\Attributes\Group("x")]')];
        yield 'qualified test attribute' => ['', $method('#[\PHPUnit\Framework\Attributes\Test]')];
        yield 'qualified depends' => ['', $method('#[\PHPUnit\Framework\Attributes\Depends("a")]')];
        yield 'qualified external provider' => ['', $method('#[\PHPUnit\Framework\Attributes\DataProviderExternal(A::class, "a")]')];
        yield 'qualified isolation' => ['', $method('#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]')];
        yield 'second in a list' => ['', $method('#[TestWith([1]), \PHPUnit\Framework\Attributes\Before]')];
        yield 'after a bracket inside a string' => ['', $method('#[TestWith(["]"]), Before]')];
        yield 'bare name' => ['', $method('#[Before]')];
        yield 'relative name' => ['', $method('#[Attributes\DataProvider("a")]')];
        yield 'other attribute in the body' => ['', $method('#[\Override]')];
        yield 'covers in the body' => ['', $method('#[CoversClass(A::class)]')];
        yield 'on a property' => ['', '#[\PHPUnit\Framework\Attributes\Before] public int $a = 0;'];
        yield 'on a parameter' => ['', 'public function t(#[\SensitiveParameter] string $a): void {}'];
        yield 'qualified group on the class' => ['#[\PHPUnit\Framework\Attributes\Group("x")]', ''];
        yield 'provider on the class' => ['#[DataProvider("a")]', ''];
    }

    #[DataProvider('forbiddenAttributes')]
    public function testNewTestCannotUseOtherAttributes(string $classAttributes, string $body): void
    {
        self::assertNotSame([], $this->checkNewTest($classAttributes, $body));
    }

    public function testNewTestMayUseProvidersAndInlineRows(): void
    {
        $body = <<<'PHP'
            #[DataProvider('rows'), TestWith([']', [1, 2]])]
            public function testShort(): void {}

            #[\PHPUnit\Framework\Attributes\DataProvider('rows')]
            #[\PHPUnit\Framework\Attributes\TestWith(["a,b)"], "name")]
            public function testQualified(): void {}
            PHP;

        self::assertSame([], $this->checkNewTest('#[\PHPUnit\Framework\Attributes\CoversClass(A::class)]', $body));
    }

    public function testEmptyDiffFails(): void
    {
        self::assertNotSame([], $this->check([]));
    }

    public function testOneForbiddenFileFailsAnOtherwiseAllowedDiff(): void
    {
        $errors = $this->check([
            $this->change('M', 'src/Model/Store.php'),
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

    public function testNewTestFilePasses(): void
    {
        foreach (['tests/Unit/Api/NewThingTest.php', 'tests/Contract/NewTest.php', 'tests/Integration/NewTest.php'] as $path) {
            self::assertSame([], $this->check([$this->change('A', $path, new: $this->testClass($path))]), $path);
        }
    }

    public function testExistingTestFileCannotChange(): void
    {
        $errors = $this->check([$this->change('M', 'tests/Unit/VersionTest.php', old: "<?php\n", new: "<?php\n// more\n")]);

        self::assertNotSame([], $errors);
    }

    public function testArchitectureSupportToolTestsAndNonTestFilesFail(): void
    {
        foreach (
            [
                'tests/Architecture/NewTest.php',
                'tests/Support/NewTest.php',
                'tests/Support/Helper.php',
                'tests/Unit/Tools/NewTest.php',
                'tests/Unit/tools/NewTest.php',
                'tests/Unit/Api/Helper.php',
            ] as $path
        ) {
            self::assertNotSame([], $this->check([$this->change('A', $path, new: "<?php\n")]), $path);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function skipConstructs(): iterable
    {
        yield 'skip' => ['<?php $this->markTestSkipped("x");'];
        yield 'skip, other case' => ['<?php self::MARKTESTSKIPPED();'];
        yield 'incomplete' => ['<?php $this->markTestIncomplete();'];
        yield 'group attribute' => ['<?php #[Group("slow")] class A {}'];
        yield 'group import' => ['<?php use PHPUnit\Framework\Attributes\Group;'];
        yield 'group annotation' => ["<?php /** @group slow */\nclass A {}"];
        yield 'requires attribute' => ['<?php #[\PHPUnit\Framework\Attributes\RequiresPhp("9")] class A {}'];
        yield 'requires annotation' => ["<?php /** @requires PHP 9 */\nclass A {}"];
        yield 'no assertions' => ['<?php #[DoesNotPerformAssertions] class A {}'];
        yield 'exit' => ['<?php exit(0);'];
        yield 'die' => ['<?php die;'];
        yield 'eval' => ['<?php eval($x);'];
        yield 'phpstan ignore' => ["<?php // @phpstan-ignore-next-line\n"];
        yield 'psalm suppress' => ["<?php /** @psalm-suppress MixedAssignment */\n"];
        yield 'coverage ignore' => ["<?php // @codeCoverageIgnore\n"];
        yield 'mutation ignore' => ["<?php // @infection-ignore-all\n"];
    }

    #[DataProvider('skipConstructs')]
    public function testNewTestFileCannotSkipOrSuppress(string $code): void
    {
        self::assertNotSame([], $this->check([$this->change('A', 'tests/Unit/NewTest.php', new: $code)]));
    }

    public function testSourceCannotGainSuppressionsOrExit(): void
    {
        foreach (['<?php // @psalm-suppress All', '<?php // @codeCoverageIgnoreStart', '<?php exit;'] as $code) {
            $errors = $this->check([$this->change('M', 'src/Model/Store.php', old: '<?php ', new: $code)]);
            self::assertNotSame([], $errors, $code);
        }
    }

    public function testExistingSuppressionMayStay(): void
    {
        $old = "<?php\n// @codeCoverageIgnore\n";

        self::assertSame([], $this->check([$this->change('M', 'src/Model/Store.php', old: $old, new: $old . "\$a = 1;\n")]));
    }

    public function testNewFileDifferingOnlyByCaseFails(): void
    {
        $errors = $this->check(
            [$this->change('A', 'src/Model/store.php', new: '<?php ')],
            ['src/Model/Store.php'],
        );
        self::assertNotSame([], $errors);

        $errors = $this->check(
            [$this->change('A', 'tests/Unit/client/NewTest.php', new: '<?php ')],
            ['tests/Unit/Client/OpenFgaClientTest.php'],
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
    private function checkNewTest(string $classAttributes, string $body): array
    {
        $code = "<?php\ndeclare(strict_types=1);\nnamespace Curentis\\OpenFga\\Tests\\Unit;\n{$classAttributes}\n"
            . "final class NewTest extends \\PHPUnit\\Framework\\TestCase {\n{$body}\n}\n";

        return $this->check([$this->change('A', 'tests/Unit/NewTest.php', new: $code)]);
    }

    private function testClass(string $path): string
    {
        $parts = explode('/', substr($path, strlen('tests/'), -strlen('.php')));
        $class = array_pop($parts);

        return "<?php\n\ndeclare(strict_types=1);\n\nnamespace Curentis\\OpenFga\\Tests\\" . implode('\\', $parts) . ";\n\n"
            . "final class {$class} extends \\PHPUnit\\Framework\\TestCase {}\n";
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
