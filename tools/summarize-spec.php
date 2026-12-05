<?php

declare(strict_types=1);

/*
 * Prints the OpenAPI document read from standard input without its prose, with sorted keys.
 *
 * Usage: git show <sha>:docs/openapiv3/apidocs.openapi.json | php summarize-spec.php
 * Exit 0 on success, 2 if the input is not a JSON object.
 */

require __DIR__ . '/SpecStructure.php';

use Curentis\OpenFga\Tools\SpecStructure;

try {
    $spec = json_decode((string) stream_get_contents(\STDIN), false, 512, \JSON_THROW_ON_ERROR);
    if (!$spec instanceof stdClass) {
        throw new RuntimeException('not a JSON object');
    }
    echo json_encode(
        (new SpecStructure())->strip($spec),
        \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR,
    ), "\n";
    exit(0);
} catch (JsonException | RuntimeException $exception) {
    fwrite(\STDERR, 'summarize-spec: ' . $exception->getMessage() . "\n");
    exit(2);
}
