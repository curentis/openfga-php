<?php

declare(strict_types=1);

namespace Curentis\OpenFga\Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;

/**
 * tools/summarize-spec.php gives reviewers the shape of the OpenAPI document without its prose.
 */
final class SpecStructureTest extends TestCase
{
    public function testStripsProseButKeepsNamesThatLookLikeProseKeys(): void
    {
        $spec = <<<'JSON'
            {
              "info": {"title": "PROSE info"},
              "tags": [{"name": "PROSE tag"}],
              "paths": {
                "/stores": {"get": {"summary": "PROSE summary", "description": "PROSE", "tags": ["PROSE"],
                  "externalDocs": {"url": "PROSE"}, "x-note": "PROSE", "operationId": "ListStores",
                  "responses": {"200": {"description": "PROSE", "content": {"application/json": {
                    "schema": {"$ref": "#/components/schemas/Store"}, "example": {"a": "PROSE"}}}}}}}
              },
              "components": {"schemas": {
                "description": {"type": "string", "title": "PROSE"},
                "Store": {"type": "object", "required": ["id"], "examples": ["PROSE"], "properties": {
                  "id": {"type": "string", "description": "PROSE", "example": "PROSE"},
                  "summary": {"type": "string"},
                  "description": {"type": "integer"},
                  "properties": {"type": "object", "description": "PROSE", "additionalProperties": {}}
                }}
              }}
            }
            JSON;

        [$code, $output] = $this->summarize($spec);

        self::assertSame(0, $code, $output);
        self::assertStringNotContainsString('PROSE', $output);
        self::assertSame(
            '{"components":{"schemas":{"Store":{"properties":{"description":{"type":"integer"},"id":{"type":"string"},'
            . '"properties":{"additionalProperties":{},"type":"object"},"summary":{"type":"string"}},"required":["id"],'
            . '"type":"object"},"description":{"type":"string"}}},"paths":{"/stores":{"get":{"operationId":"ListStores",'
            . '"responses":{"200":{"content":{"application/json":{"schema":{"$ref":"#/components/schemas/Store"}}}}}}}}}',
            json_encode(json_decode($output, false, 64, JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        );
    }

    public function testVendoredSpecKeepsItsStructure(): void
    {
        $spec = (string) file_get_contents(dirname(__DIR__, 3) . '/spec/openapi.json');

        [$code, $output] = $this->summarize($spec);

        self::assertSame(0, $code, $output);
        self::assertStringContainsString('"/stores/{store_id}/check"', $output);
        self::assertStringNotContainsString('"description": "', $output);
    }

    public function testInvalidJsonFails(): void
    {
        self::assertSame(2, $this->summarize('{')[0]);
    }

    /**
     * @return array{int, string}
     */
    private function summarize(string $spec): array
    {
        $file = tempnam(sys_get_temp_dir(), 'spec');
        self::assertIsString($file);
        file_put_contents($file, $spec);
        $script = dirname(__DIR__, 3) . '/tools/summarize-spec.php';
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' < ' . escapeshellarg($file) . ' 2>&1', $output, $code);
        unlink($file);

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
}
