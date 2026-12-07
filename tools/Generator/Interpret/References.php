<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator\Interpret;

use Ineersa\AcpSdk\Tools\Generator\Support\Assert;

/**
 * The references between definitions of the schema.
 *
 * @internal
 */
final class References
{
    /**
     * The name a `$ref` gives: `Foo` for `#/$defs/Foo`.
     *
     * @param array<string, mixed> $node
     */
    public static function name(array $node): string
    {
        $ref = Assert::string($node['$ref'] ?? null, '$ref');
        if (1 !== preg_match('/^#\/\$defs\/([A-Za-z0-9_]+)$/', $ref, $m)) {
            Assert::fail($ref, 'unsupported reference');
        }

        return $m[1];
    }

    /**
     * The definitions referenced anywhere but inside a union's members or an alternative shape.
     *
     * @param array<string, array<string, mixed>> $definitions
     * @param array<string, mixed>                $root        the document without its definitions
     *
     * @return list<string>
     */
    public static function direct(array $definitions, array $root): array
    {
        $refs = [];
        $walk = static function (mixed $node, string $path) use (&$walk, &$refs): void {
            if (!\is_array($node)) {
                return;
            }
            if (isset($node['$ref']) && \is_string($node['$ref']) && !preg_match('/^(anyOf|oneOf)\[\d+\]((\.|\.)?(anyOf|oneOf)\[\d+\]\.allOf\[\d+\]|\.allOf\[\d+\])$/', $path)) {
                $refs[] = self::name($node);
            }
            foreach ($node as $key => $value) {
                $walk($value, \is_int($key) ? "{$path}[{$key}]" : ('' === $path ? (string) $key : "{$path}.{$key}"));
            }
        };
        $walk($root, '');
        foreach ($definitions as $definition) {
            $walk($definition, '');
        }

        return array_values(array_unique($refs));
    }

    private function __construct()
    {
    }
}
