<?php

declare(strict_types=1);

namespace Curentis\OpenFga\Tools\Codegen\Generator;

final class NameConverter
{
    public static function schemaToClassName(string $schemaName): string
    {
        if ($schemaName === 'Object') {
            return 'FgaObject';
        }

        $name = $schemaName;
        if (str_starts_with($name, 'v1.')) {
            $name = substr($name, 3);
        }

        $parts = explode('.', $name);

        return self::identifier(implode('', array_map(
            static fn(string $part): string => self::toStudlyCase($part),
            $parts,
        )), $schemaName);
    }

    public static function jsonPropertyToPhp(string $jsonName): string
    {
        $specName = $jsonName;
        if (str_starts_with($jsonName, '@')) {
            $jsonName = 'at_' . substr($jsonName, 1);
        }

        if ($jsonName === 'this') {
            return 'thisUserset';
        }

        $parts = explode('_', $jsonName);

        return self::identifier($parts[0] . implode('', array_map(
            static fn(string $p): string => ucfirst($p),
            array_slice($parts, 1),
        )), $specName);
    }

    public static function phpPropertyToJson(string $phpName): string
    {
        if (str_starts_with($phpName, 'at') && strlen($phpName) > 2 && ctype_upper($phpName[2])) {
            return '@' . lcfirst(substr($phpName, 2));
        }

        return strtolower(preg_replace('/([a-z])([A-Z])/', '$1_$2', $phpName) ?? $phpName);
    }

    /**
     * Spec names are written into generated source unquoted, so nothing but an identifier may pass.
     */
    private static function identifier(string $phpName, string $specName): string
    {
        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*+\z/', $phpName) !== 1) {
            throw new \RuntimeException(sprintf('Spec name is not usable as a PHP identifier: %s', var_export($specName, true)));
        }

        return $phpName;
    }

    private static function toStudlyCase(string $value): string
    {
        $value = str_replace(['_', '-'], ' ', $value);
        $value = ucwords($value, ' ');

        return str_replace(' ', '', $value);
    }
}
