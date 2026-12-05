<?php

declare(strict_types=1);

namespace Curentis\OpenFga\Tools;

/**
 * Removes the free text from an OpenAPI document, so reviewers compare its shape without reading
 * upstream prose. Must stay free of Composer autoloading: it runs from the base branch's copy.
 */
final class SpecStructure
{
    private const PROSE_KEYS = ['description', 'summary', 'title', 'example', 'examples', 'externalDocs', 'info', 'tags'];

    /** Keywords whose keys are names chosen by the API, such as a property called "description". */
    private const NAME_MAPS = [
        'callbacks', 'content', 'headers', 'links', 'mapping', 'parameters', 'paths', 'patternProperties',
        'properties', 'requestBodies', 'responses', 'schemas', 'securitySchemes', 'variables',
    ];

    public function strip(mixed $node, bool $keysAreNames = false): mixed
    {
        if (is_array($node)) {
            return array_map(fn(mixed $item): mixed => $this->strip($item), $node);
        }
        if (!$node instanceof \stdClass) {
            return $node;
        }

        // Interpolated because PHP turns numeric names, such as response codes, into integer keys.
        $kept = array_filter(
            get_object_vars($node),
            static fn(int|string $key): bool => $keysAreNames
                || !(in_array("{$key}", self::PROSE_KEYS, true) || str_starts_with("{$key}", 'x-')),
            \ARRAY_FILTER_USE_KEY,
        );
        ksort($kept, \SORT_STRING);
        $keys = array_keys($kept);

        return (object) array_combine($keys, array_map(
            fn(int|string $key, mixed $value): mixed => $this->strip(
                $value,
                !$keysAreNames && in_array("{$key}", self::NAME_MAPS, true),
            ),
            $keys,
            array_values($kept),
        ));
    }
}
