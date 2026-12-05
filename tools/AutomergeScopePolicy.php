<?php

declare(strict_types=1);

namespace Curentis\OpenFga\Tools;

/**
 * Decides whether a diff is small and safe enough to be auto-merged by the OpenFGA API sync.
 *
 * Everything not listed here is rejected. This file runs from the base branch's copy, so it must
 * stay free of Composer autoloading and of any dependency outside PHP itself.
 */
final class AutomergeScopePolicy
{
    /** Excluded even though a pattern below would allow them (compared case-insensitively). */
    private const EXCLUDED = [
        'docs/automation.md',
        'docs/openfga-api-automation.md',
    ];

    /** The only PHPUnit imports a new test may have; none of them can skip, group or alias. */
    private const PHPUNIT_IMPORTS = [
        'PHPUnit\\Framework\\TestCase',
        'PHPUnit\\Framework\\Attributes\\CoversClass',
        'PHPUnit\\Framework\\Attributes\\DataProvider',
        'PHPUnit\\Framework\\Attributes\\TestWith',
    ];

    private const EXCLUDED_PREFIXES = [
        'tests/unit/tools/',
    ];

    private const SUPPRESSIONS = [
        '@phpstan-ignore',
        '@psalm-suppress',
        '@psalm-ignore',
        '@psalm-taint-escape',
        '@codecoverageignore',
        '@infection-ignore',
    ];

    /**
     * Skip, group-exclusion and no-assertion constructs that must not appear in a new test.
     */
    private const SKIP_PATTERNS = [
        '/markTestSkipped|markTestIncomplete|expectNotToPerformAssertions/i',
        '/@(group|requires|doesNotPerformAssertions)\b/i',
        '/Attributes\\\\(Group\b|Requires|DoesNotPerformAssertions)/i',
        '/#\[\s*(Group\b|Requires|DoesNotPerformAssertions)/i',
        '/SkippedWith|SkippedTest|IncompleteTest/i',
    ];

    /** "/**" must be followed by whitespace: "/**\/" is a whole comment and what follows it is code. */
    private const SCHEMAS_PATTERN = '~\A<\?php\s++declare\(strict_types=1\);\s++'
        . '(?:/\*\*\s(?:(?!\*/).)*+\*/\s*+)?+'
        . 'return\s++\[\s*+(?:(?:\d++\s*+=>\s*+)?+\'[A-Za-z0-9_]++(?:\.[A-Za-z0-9_]++)*+\'\s*+,\s*+)*+\]\s*+;\s*+\z~s';

    /**
     * @param list<array{status: string, oldMode: string, newMode: string, path: string, old: string, new: string}> $changes
     *                                                                                                                      one entry per path, with renames already split into a deletion and an addition
     * @param list<string>                                                                                         $basePaths every file in the base tree
     *
     * @return list<string> violations; an empty list means the diff is in scope
     */
    public function check(array $changes, array $basePaths): array
    {
        if ($changes === []) {
            return ['the diff is empty: there is nothing to merge'];
        }

        $knownCasing = $this->casingByLowercase($basePaths);
        $errors = [];
        foreach ($changes as $change) {
            $reason = $this->reject($change, $knownCasing);
            if ($reason !== null) {
                $errors[] = self::printable($change['path']) . ': ' . $reason;
            }
        }

        return $errors;
    }

    /**
     * Replaces anything that could start a new output line or a CI workflow command.
     */
    public static function printable(string $value): string
    {
        return preg_replace('/[^\x20-\x7e]/', '?', $value) ?? '?';
    }

    /**
     * @param array{status: string, oldMode: string, newMode: string, path: string, old: string, new: string} $change
     * @param array<string, string>                                                                          $knownCasing
     */
    private function reject(array $change, array $knownCasing): ?string
    {
        $path = $change['path'];
        $status = $change['status'];

        // Plain ASCII segments that do not start with a dot: no traversal, dotfiles or look-alike names.
        if (preg_match('#\A[A-Za-z0-9_-][A-Za-z0-9_.-]*+(?:/[A-Za-z0-9_-][A-Za-z0-9_.-]*+)*+\z#', $path) !== 1) {
            return 'unexpected characters or a dotfile in the path';
        }
        if ($status !== 'A' && $status !== 'M') {
            return 'deletions, renames and type changes need a human';
        }
        $expectedOldMode = $status === 'A' ? '000000' : '100644';
        if ($change['newMode'] !== '100644' || $change['oldMode'] !== $expectedOldMode) {
            return 'only regular, non-executable files (no symlinks or submodules)';
        }
        if ($status === 'A' && $this->collidesByCase($path, $knownCasing)) {
            return 'differs only by letter case from an existing path';
        }

        $lower = strtolower($path);
        if (in_array($lower, self::EXCLUDED, true)) {
            return 'excluded from auto-merge';
        }
        foreach (self::EXCLUDED_PREFIXES as $prefix) {
            if (str_starts_with($lower, $prefix)) {
                return 'excluded from auto-merge';
            }
        }

        return $this->rejectContents($change);
    }

    /**
     * @param array{status: string, oldMode: string, newMode: string, path: string, old: string, new: string} $change
     */
    private function rejectContents(array $change): ?string
    {
        $path = $change['path'];
        $old = $change['old'];
        $new = $change['new'];

        if ($path === 'spec/openapi.json') {
            return null;
        }
        if (preg_match('#\Adocs/[a-z0-9-]+\.md\z#', $path) === 1) {
            // New files here could be agent instruction files, which later sessions would load.
            return $change['status'] === 'M' ? $this->rejectDocs($old, $new) : 'only existing documentation pages may change';
        }
        if ($path === 'spec/SOURCE') {
            return preg_match('#\Aopenfga/api@[0-9a-f]{40}\n?\z#', $new) === 1
                ? null
                : 'must be exactly "openfga/api@<40 hex characters>"';
        }
        if ($path === 'CHANGELOG.md') {
            return $this->rejectChangelog($old, $new);
        }
        if ($path === 'tools/codegen/schemas.php') {
            // codegen require()s this file, so it may only ever return a list of schema names.
            return preg_match(self::SCHEMAS_PATTERN, $new) === 1 ? null : 'may only return a list of schema names';
        }
        // Flat only: codegen:check does not look into subdirectories of src/Model.
        if (preg_match('#\Asrc/Model/[A-Za-z0-9_]+\.php\z#', $path) === 1) {
            return $this->rejectCode($old, $new);
        }
        if (preg_match('#\Atests/(Unit|Contract|Integration)/.*Test\.php\z#', $path) === 1) {
            if ($change['status'] !== 'A') {
                return 'existing tests are immutable for auto-merge: add a new test file instead';
            }
            foreach (self::SKIP_PATTERNS as $pattern) {
                if (preg_match($pattern, $new) === 1) {
                    return 'new tests must not skip, mark incomplete, group or disable assertions';
                }
            }

            if (!$this->hasOnlyAllowedAttributes($new)) {
                return 'new tests may only use CoversClass on the class, and DataProvider and TestWith inside it';
            }
            if (!$this->isSelfContainedTestClass($path, $new)) {
                return 'a new test must be one final class in the namespace of its path, with plain imports';
            }

            return $this->rejectCode($old, $new);
        }

        return 'not on the auto-merge allow-list';
    }

    private function rejectCode(string $old, string $new): ?string
    {
        foreach (self::SUPPRESSIONS as $marker) {
            if (substr_count(strtolower($new), $marker) > substr_count(strtolower($old), $marker)) {
                return 'adds a static analysis, coverage or mutation suppression';
            }
        }
        if ($this->countExitAndEval($new) > $this->countExitAndEval($old)) {
            return 'adds exit, die or eval';
        }

        return null;
    }

    private function countExitAndEval(string $code): int
    {
        $count = 0;
        foreach (\PhpToken::tokenize($code) as $token) {
            $qualified = $token->is(\T_NAME_FULLY_QUALIFIED) && in_array(strtolower($token->text), ['\\exit', '\\die'], true);
            if ($qualified || $token->is([\T_EXIT, \T_EVAL])) {
                ++$count;
            }
        }

        return $count;
    }

    /**
     * An allow-list, because PHPUnit attributes can skip, group, isolate or reorder tests, and can be
     * written fully qualified so that no import shows them.
     */
    private function hasOnlyAllowedAttributes(string $code): bool
    {
        $braces = 0;
        $nesting = null; // null outside an attribute list, otherwise the bracket depth inside it
        $expectsName = false;
        foreach (\PhpToken::tokenize($code) as $token) {
            if ($token->is([\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT])) {
                continue;
            }
            // By id throughout, so that brackets which are only text in a string are not counted.
            if ($nesting === null) {
                if ($token->is(\T_ATTRIBUTE)) {
                    $nesting = 0;
                    $expectsName = true;
                } elseif ($token->is([\ord('{'), \T_CURLY_OPEN, \T_DOLLAR_OPEN_CURLY_BRACES])) {
                    ++$braces;
                } elseif ($token->is(\ord('}'))) {
                    --$braces;
                }

                continue;
            }
            if ($expectsName && !$token->is(\ord(']'))) {
                $allowed = $braces === 0 ? ['CoversClass'] : ['DataProvider', 'TestWith'];
                $name = ltrim($token->text, '\\');
                $short = str_starts_with($name, 'PHPUnit\\Framework\\Attributes\\')
                    ? substr($name, strlen('PHPUnit\\Framework\\Attributes\\'))
                    : $token->text;
                if (!in_array($short, $allowed, true)) {
                    return false;
                }
                $expectsName = false;

                continue;
            }
            if ($token->is([\ord('('), \ord('['), \ord('{')])) {
                ++$nesting;
            } elseif ($token->is([\ord(')'), \ord('}')])) {
                --$nesting;
            } elseif ($token->is(\ord(']'))) {
                if ($nesting === 0) {
                    $nesting = null;
                } else {
                    --$nesting;
                }
            } elseif ($nesting === 0 && $token->is(\ord(','))) {
                $expectsName = true;
            }
        }

        return true;
    }

    /**
     * PHPUnit loads every test file into one process, so code outside the class (functions that shadow
     * built-ins, other namespaces, top-level statements) could change how existing tests behave.
     */
    private function isSelfContainedTestClass(string $path, string $code): bool
    {
        $outline = [];
        $depth = 0;
        foreach (\PhpToken::tokenize($code) as $index => $token) {
            if (($index === 0 && $token->is(\T_OPEN_TAG)) || $token->is([\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT])) {
                continue;
            }
            // By id: is('}') would also match the text "}" inside an interpolated string.
            if ($token->is([\ord('{'), \T_CURLY_OPEN, \T_DOLLAR_OPEN_CURLY_BRACES])) {
                if ($depth++ === 0) {
                    $outline[] = '{';
                }
            } elseif ($token->is(\ord('}'))) {
                if (--$depth === 0) {
                    $outline[] = '}';
                }
            } elseif ($depth === 0) {
                $outline[] = $token->text;
            }
        }

        $segments = explode('/', substr($path, strlen('tests/'), -strlen('.php')));
        $class = array_pop($segments);
        $namespace = implode('\\', ['Curentis', 'OpenFga', 'Tests', ...$segments]);
        $name = '[A-Za-z0-9_\\\\]++';
        $pattern = '~\Adeclare \( strict_types = 1 \) ; namespace ' . preg_quote($namespace, '~') . ' ; '
            . '(?<imports>(?:use ' . $name . ' ; )*+)'
            . '(?:#\[ (?:\\\\?PHPUnit\\\\Framework\\\\Attributes\\\\)?CoversClass \( ' . $name . ' :: class \) \] )*+'
            . 'final class ' . preg_quote($class, '~')
            . '(?: extends ' . $name . ')?+(?: implements ' . $name . '(?: , ' . $name . ')*+)?+ \{ \}\z~';
        if (preg_match($pattern, implode(' ', $outline), $match) !== 1) {
            return false;
        }

        preg_match_all('~use (\S++) ;~', $match['imports'], $imports);
        foreach ($imports[1] as $import) {
            $isPhpUnit = str_starts_with(strtolower(ltrim($import, '\\')), 'phpunit');
            if ($isPhpUnit && !in_array($import, self::PHPUNIT_IMPORTS, true)) {
                return false;
            }
        }

        return true;
    }

    private function rejectDocs(string $old, string $new): ?string
    {
        $added = $this->addedLines(explode("\n", $old), explode("\n", $new));
        if ($added === null) {
            return 'existing documentation may only gain lines';
        }

        // A new link definition or fence can silently change what existing text links to or shows. "]:" is
        // matched anywhere because definitions can be indented, quoted, or have a label wrapped over lines.
        return preg_match('/<!--|\r|\]:|```|~~~/', implode("\n", $added)) === 1
            ? 'adds an HTML comment, carriage return, link definition or code fence'
            : null;
    }

    /**
     * @param list<string> $old
     * @param list<string> $new
     *
     * @return list<string>|null the inserted lines, or null if any old line was changed, moved or removed
     */
    private function addedLines(array $old, array $new): ?array
    {
        $added = [];
        $next = 0;
        foreach ($new as $line) {
            if ($next < count($old) && $line === $old[$next]) {
                ++$next;

                continue;
            }
            $added[] = $line;
        }

        return $next === count($old) ? $added : null;
    }

    /**
     * Only new lines under "## [Unreleased]", none of which can open a release section.
     */
    private function rejectChangelog(string $old, string $new): ?string
    {
        $before = $this->splitChangelog($old);
        $after = $this->splitChangelog($new);
        if ($before === null || $after === null) {
            return 'needs exactly one "## [Unreleased]" heading';
        }
        if ($before[0] !== $after[0] || $before[2] !== $after[2]) {
            return 'only the [Unreleased] section may change';
        }

        $added = $this->addedLines($before[1], $after[1]);
        if ($added === null) {
            return 'existing entries must not be changed or removed';
        }
        foreach ($added as $line) {
            if (preg_match('/\A {0,3}(#{1,2}(?!#)|=+\s*\z|-+\s*\z|\[[^\]]*\]:)|##\s*+\[|#\s*+\[?v?\d+\.\d+|<!--|<h[1-6]|\r/i', $line) === 1) {
                return 'adds a heading, link definition or HTML comment';
            }
        }

        return null;
    }

    /**
     * @return array{list<string>, list<string>, list<string>}|null heading and above, Unreleased body, the rest
     */
    private function splitChangelog(string $changelog): ?array
    {
        $lines = explode("\n", $changelog);
        $headings = array_keys($lines, '## [Unreleased]', true);
        if (count($headings) !== 1) {
            return null;
        }
        $start = $headings[0] + 1;
        $end = $start;
        while ($end < count($lines) && preg_match('/\A(## |\[[^\]]+\]:\s)/', $lines[$end]) !== 1) {
            ++$end;
        }

        return [
            array_slice($lines, 0, $start),
            array_slice($lines, $start, $end - $start),
            array_slice($lines, $end),
        ];
    }

    /**
     * @param list<string> $paths
     *
     * @return array<string, string> lowercase file or directory path to its real spelling
     */
    private function casingByLowercase(array $paths): array
    {
        $casing = [];
        foreach ($paths as $path) {
            foreach ($this->prefixes($path) as $prefix) {
                $casing[strtolower($prefix)] = $prefix;
            }
        }

        return $casing;
    }

    /**
     * @param array<string, string> $knownCasing
     */
    private function collidesByCase(string $path, array $knownCasing): bool
    {
        foreach ($this->prefixes($path) as $prefix) {
            $existing = $knownCasing[strtolower($prefix)] ?? null;
            if ($existing !== null && $existing !== $prefix) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string> every directory leading to the path, then the path itself
     */
    private function prefixes(string $path): array
    {
        $prefixes = [];
        $current = '';
        foreach (explode('/', $path) as $segment) {
            $current = $current === '' ? $segment : $current . '/' . $segment;
            $prefixes[] = $current;
        }

        return $prefixes;
    }
}
