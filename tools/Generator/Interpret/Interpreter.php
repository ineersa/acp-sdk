<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator\Interpret;

use Ineersa\AcpSdk\Tools\Generator\Model;
use Ineersa\AcpSdk\Tools\Generator\Model\AliasDefinition;
use Ineersa\AcpSdk\Tools\Generator\Model\AnyDefinition;
use Ineersa\AcpSdk\Tools\Generator\Model\Definition;
use Ineersa\AcpSdk\Tools\Generator\Model\EnumCase;
use Ineersa\AcpSdk\Tools\Generator\Model\EnumDefinition;
use Ineersa\AcpSdk\Tools\Generator\Model\IgnoredDefinition;
use Ineersa\AcpSdk\Tools\Generator\Model\ObjectDefinition;
use Ineersa\AcpSdk\Tools\Generator\Model\PolyListDefinition;
use Ineersa\AcpSdk\Tools\Generator\Model\ScalarType;
use Ineersa\AcpSdk\Tools\Generator\Model\ScalarUnionType;
use Ineersa\AcpSdk\Tools\Generator\Model\UnionDefinition;
use Ineersa\AcpSdk\Tools\Generator\Support\Assert;

/**
 * Classifies every definition of the schema: the first stage of turning the document into the model.
 *
 * @internal
 */
final class Interpreter
{
    public function interpret(Document $document): Model
    {
        $definitions = [];
        foreach ($document->definitions as $name => $def) {
            $definitions[$name] = $this->classify($name, $def);
        }
        $types = new TypeResolver();
        $objects = new ObjectInterpreter($types);

        return new Model($document->tag, $definitions, References::direct($document->definitions, $document->root), $types, $objects, new UnionInterpreter($objects));
    }

    /**
     * @param array<string, mixed> $def
     */
    private function classify(string $name, array $def): Definition
    {
        $ctx = "def {$name}";
        $unsupported = array_diff(array_keys($def), ['description', 'title', 'type', 'properties', 'required', 'anyOf', 'oneOf', 'discriminator', 'x-docs-ignore', 'x-method', 'x-side', 'format', 'minimum', 'maximum']);
        if ([] !== $unsupported) {
            Assert::fail($ctx, 'unsupported keywords '.implode(', ', $unsupported));
        }
        if ([] === array_diff(array_keys($def), ['description'])) {
            return new AnyDefinition($name, self::description($def));
        }
        if (isset($def['x-docs-ignore'])) {
            return new IgnoredDefinition($name, self::description($def));
        }

        $declaredTypes = array_map(Assert::string(...), (array) ($def['type'] ?? []));
        $types = array_values(array_diff($declaredTypes, ['null']));
        $nullable = \count($types) !== \count($declaredTypes);
        $hasAlternatives = isset($def['anyOf']) || isset($def['oneOf']);
        $consts = self::consts($def);

        if (!$hasAlternatives && !isset($def['properties']) && [] !== $types) {
            if (['object'] === $types) {
                // a bare object marker such as {"type": "object"}
                return new ObjectDefinition($name, self::description($def), [], [], $consts, null, null);
            }
            $scalar = TypeResolver::scalars($types, $ctx);
            $type = 1 === \count($scalar) ? new ScalarType($scalar[0], $nullable) : new ScalarUnionType($scalar, null, $nullable);

            return new AliasDefinition($name, self::description($def), $type, null);
        }

        if ($hasAlternatives) {
            $members = Assert::array($def['oneOf'] ?? $def['anyOf'], $ctx);
            if ('object' === ($def['type'] ?? null)) {
                // An object whose shape depends on one of its members: a union discriminated by an undeclared
                // property, or a plain object whose alternative shapes are folded into optional properties.
                $discriminator = self::discriminator($members, $def);
                $common = Assert::array($def['properties'] ?? [], $ctx);
                $commonRequired = array_values(array_map(Assert::string(...), Assert::array($def['required'] ?? [], $ctx)));
                if (null !== $discriminator && !isset($common[$discriminator])) {
                    return new UnionDefinition($name, self::description($def), $discriminator, $common, $commonRequired, $consts, $members);
                }

                return new ObjectDefinition($name, self::description($def), $common, $commonRequired, $consts, $discriminator, $members);
            }
            if (self::isEnum($members)) {
                $cases = self::cases($members, $name);

                return new EnumDefinition($name, self::description($def), 'integer' === ($members[0]['type'] ?? null) ? 'int' : 'string', !self::isClosed($members), $cases);
            }
            $objectShaped = array_filter($members, static fn (array $m): bool => isset($m['properties']) || isset($m['allOf']) || isset($m['anyOf']) || isset($m['oneOf']));
            if ([] === $objectShaped) {
                // plain typed members: a scalar union, or a union of array shapes
                $isArrayUnion = !isset($def['discriminator']);
                foreach ($members as $i => $member) {
                    $isArrayUnion = $isArrayUnion && 'array' === ($member['type'] ?? null);
                    if ($isArrayUnion) {
                        $items = Assert::array($member['items'] ?? null, "{$ctx} member {$i} items");
                        $isArrayUnion = isset($items['$ref']) && !isset($items['type']);
                    }
                }
                if ($isArrayUnion) {
                    $classes = array_map(References::name(...), array_column($members, 'items'));

                    return new PolyListDefinition($name, self::description($def), $classes);
                }

                $memberTypes = self::memberTypes($members);
                if ([] === $memberTypes) {
                    Assert::fail($ctx, 'unsupported union members');
                }
                $unionTypes = TypeResolver::scalars(array_values(array_diff($memberTypes, ['null'])), $ctx);
                $itemCheck = null;
                foreach ($members as $member) {
                    // an array member carries the type of its items, e.g. a list of strings
                    if ('array' === ($member['type'] ?? null)) {
                        $items = Assert::array($member['items'] ?? null, "{$ctx} items");
                        if ('string' !== ($items['type'] ?? null)) {
                            Assert::fail($ctx, 'unsupported array member');
                        }
                        $itemCheck = '\is_string';
                    }
                }

                return new AliasDefinition($name, self::description($def), new ScalarUnionType($unionTypes, $itemCheck, \in_array('null', $memberTypes, true)), null);
            }
            if (1 === \count($members) && !isset($members[0]['properties']) && isset($members[0]['allOf'])) {
                // alias for a single payload, e.g. AvailableCommandInput
                $target = References::name(Assert::array(Assert::array($members[0]['allOf'], $ctx)[0], $ctx));

                return new AliasDefinition($name, self::description($def), null, $target);
            }

            $discriminator = self::discriminator($members, $def);

            return new UnionDefinition($name, self::description($def), $discriminator, [], [], $consts, $members);
        }

        if ('object' === ($def['type'] ?? null)) {
            $properties = Assert::array($def['properties'] ?? [], $ctx);
            $required = array_values(array_map(Assert::string(...), Assert::array($def['required'] ?? [], $ctx)));

            return new ObjectDefinition($name, self::description($def), $properties, $required, $consts, null, null);
        }

        Assert::fail($ctx, 'unsupported definition');
    }

    /**
     * The description, read once the definition is classified and nothing else about it can fail: as in the old file,
     * a rejected definition whose description is not a string fails without a warning first.
     *
     * @param array<string, mixed> $def
     */
    private static function description(array $def): string
    {
        return trim((string) ($def['description'] ?? ''));
    }

    /**
     * @param array<string, mixed> $def
     *
     * @return array<string, string>
     */
    private static function consts(array $def): array
    {
        $consts = [];
        foreach (['x-method' => 'METHOD', 'x-side' => 'SIDE'] as $key => $const) {
            if (isset($def[$key])) {
                $consts[$const] = Assert::string($def[$key], $key);
            }
        }

        return $consts;
    }

    /**
     * @param array<int, array<string, mixed>> $members
     *
     * @return list<string>
     */
    private static function memberTypes(array $members): array
    {
        $types = [];
        foreach ($members as $member) {
            if (!isset($member['type']) || !\is_string($member['type'])) {
                return [];
            }
            $types[] = $member['type'];
        }

        return $types;
    }

    /**
     * @param array<int, array<string, mixed>> $members
     */
    private static function isEnum(array $members): bool
    {
        foreach ($members as $member) {
            if (isset($member['properties']) || isset($member['allOf']) || isset($member['anyOf']) || isset($member['oneOf'])) {
                return false;
            }
        }

        return \count(array_filter($members, static fn (array $m): bool => \array_key_exists('const', $m))) >= \count($members) - 1;
    }

    /**
     * @param array<int, array<string, mixed>> $members
     */
    private static function isClosed(array $members): bool
    {
        foreach ($members as $member) {
            if (!\array_key_exists('const', $member)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<int, array<string, mixed>> $members
     *
     * @return list<EnumCase>
     */
    private static function cases(array $members, string $name): array
    {
        $cases = [];
        foreach ($members as $member) {
            if (!\array_key_exists('const', $member)) {
                continue;
            }
            $value = $member['const'];
            if (!\is_string($value) && !\is_int($value)) {
                Assert::fail("def {$name}", 'enum constants must be strings or integers');
            }
            $cases[] = new EnumCase($value, isset($member['title']) ? Assert::string($member['title']) : null);
        }

        return $cases;
    }

    /**
     * The property that tells the members of a union apart, when there is one.
     *
     * @param array<int, array<string, mixed>> $members
     * @param array<string, mixed>             $def
     */
    private static function discriminator(array $members, array $def): ?string
    {
        if (isset($def['discriminator']['propertyName'])) {
            return Assert::string($def['discriminator']['propertyName']);
        }
        $candidates = [];
        foreach ($members as $member) {
            foreach (Assert::array($member['properties'] ?? []) as $prop => $schema) {
                if (\is_array($schema) && \array_key_exists('const', $schema)) {
                    $candidates[] = (string) $prop;
                }
            }
        }
        $candidates = array_values(array_unique($candidates));

        return 1 === \count($candidates) ? $candidates[0] : null;
    }
}
