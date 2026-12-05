<?php

declare(strict_types=1);

namespace Curentis\OpenFga\Tests\Unit\Tools\Codegen;

use Curentis\OpenFga\Tools\Codegen\Generator\NameConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Spec names become PHP identifiers, so anything else must stop code generation.
 */
final class NameConverterTest extends TestCase
{
    public function testConvertsNamesUsedByTheSpec(): void
    {
        self::assertSame('Difference', NameConverter::schemaToClassName('v1.Difference'));
        self::assertSame('FgaObject', NameConverter::schemaToClassName('Object'));
        self::assertSame('continuationToken', NameConverter::jsonPropertyToPhp('continuation_token'));
        self::assertSame('atType', NameConverter::jsonPropertyToPhp('@type'));
        self::assertSame('thisUserset', NameConverter::jsonPropertyToPhp('this'));
    }

    /** @return iterable<string, array{string}> */
    public static function notIdentifiers(): iterable
    {
        yield 'empty' => [''];
        yield 'leading digit' => ['1abc'];
        yield 'punctuation' => ['a;b'];
        yield 'bracket' => ['a)'];
        yield 'newline' => ["abc\n"];
        yield 'comment' => ['a/*b'];
    }

    #[DataProvider('notIdentifiers')]
    public function testPropertyNameThatIsNotAnIdentifierIsRejected(string $name): void
    {
        $this->expectException(\RuntimeException::class);

        NameConverter::jsonPropertyToPhp($name);
    }

    #[DataProvider('notIdentifiers')]
    public function testSchemaNameThatIsNotAnIdentifierIsRejected(string $name): void
    {
        $this->expectException(\RuntimeException::class);

        NameConverter::schemaToClassName($name);
    }
}
