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
use Ineersa\AcpSdk\Tools\Generator\Model\EnumDefinition;
use Ineersa\AcpSdk\Tools\Generator\Model\EnumType;
use Ineersa\AcpSdk\Tools\Generator\Model\ListType;
use Ineersa\AcpSdk\Tools\Generator\Model\MapType;
use Ineersa\AcpSdk\Tools\Generator\Model\MixedType;
use Ineersa\AcpSdk\Tools\Generator\Model\ObjectDefinition;
use Ineersa\AcpSdk\Tools\Generator\Model\ObjectType;
use Ineersa\AcpSdk\Tools\Generator\Model\PolyListDefinition;
use Ineersa\AcpSdk\Tools\Generator\Model\PolyListType;
use Ineersa\AcpSdk\Tools\Generator\Model\ScalarType;
use Ineersa\AcpSdk\Tools\Generator\Model\ScalarUnionType;
use Ineersa\AcpSdk\Tools\Generator\Model\Type;
use Ineersa\AcpSdk\Tools\Generator\Model\UnionDefinition;
use Ineersa\AcpSdk\Tools\Generator\Model\UnionType;
use Ineersa\AcpSdk\Tools\Generator\Support\Assert;

/**
 * Resolves the schema fragments that give a property, a list item or a map value its type.
 *
 * @internal
 */
final class TypeResolver
{
    /**
     * The definitions whose type is being resolved, outermost first: one of them met again is a reference cycle.
     *
     * @var array<string, true>
     */
    private array $resolving = [];

    /**
     * @param list<string> $types
     *
     * @return list<string>
     */
    public static function scalars(array $types, string $ctx): array
    {
        // `number` is the union of int and float; the resulting PHP union type lists each member once
        $map = ['string' => ['string'], 'integer' => ['int'], 'number' => ['int', 'float'], 'boolean' => ['bool'], 'array' => ['array']];
        $out = [];
        foreach ($types as $type) {
            if (!isset($map[$type])) {
                Assert::fail($ctx, "unsupported type {$type}");
            }
            foreach ($map[$type] as $member) {
                $out[$member] = true;
            }
        }
        $ordered = [];
        foreach (['string', 'int', 'float', 'bool', 'array'] as $member) {
            if (isset($out[$member])) {
                $ordered[] = $member;
            }
        }

        return $ordered;
    }

    /**
     * Resolves a schema fragment to a type.
     *
     * @param array<string, mixed> $schema
     */
    public function resolve(array $schema, Model $model, string $ctx): Type
    {
        if (isset($schema['$ref'])) {
            return $this->ofDefinition(References::name($schema), $model);
        }
        if (isset($schema['allOf'])) {
            $all = Assert::array($schema['allOf'], $ctx);
            if (1 !== \count($all)) {
                Assert::fail($ctx, 'allOf with several members');
            }

            return $this->resolve(Assert::array($all[0], $ctx), $model, $ctx);
        }
        if (isset($schema['anyOf']) || isset($schema['oneOf'])) {
            $branches = Assert::array($schema['anyOf'] ?? $schema['oneOf'], $ctx);
            $rest = [];
            foreach ($branches as $branch) {
                $branch = Assert::array($branch, $ctx);
                if ('null' === ($branch['type'] ?? null) && 1 === \count($branch)) {
                    continue;
                }
                $rest[] = $branch;
            }
            if (1 !== \count($rest)) {
                Assert::fail($ctx, 'anyOf/oneOf with several non-null branches');
            }
            $type = $this->resolve($rest[0], $model, $ctx);

            return $type->withNullable($type->nullable || \count($rest) < \count($branches));
        }

        $annotations = ['description', 'x-deserialize-default-on-error', 'x-deserialize-default-on-null', 'x-deserialize-skip-invalid-items', 'default', 'title'];
        if (!isset($schema['type'])) {
            if ([] !== array_diff(array_keys($schema), $annotations)) {
                Assert::fail($ctx, 'unsupported schema fragment');
            }

            return new MixedType(false);
        }

        $declared = array_map(Assert::string(...), (array) $schema['type']);
        $nullable = \in_array('null', $declared, true);
        $types = array_values(array_diff($declared, ['null']));
        if ([] === $types || [] !== array_diff($types, ['string', 'integer', 'number', 'boolean', 'array', 'object'])) {
            Assert::fail($ctx, 'unsupported type declaration');
        }
        // validation keywords that the generated code documents but does not enforce
        $keywords = [
            'string' => ['const', 'enum', 'minLength', 'maxLength', 'format', 'pattern'],
            'integer' => ['const', 'enum', 'minimum', 'maximum', 'format'],
            'number' => ['const', 'enum', 'minimum', 'maximum', 'format'],
            'boolean' => ['const', 'enum'],
            'array' => ['items'],
            'object' => ['additionalProperties', 'properties', 'required'],
        ];
        foreach ($types as $declaredType) {
            if ([] !== array_diff(array_keys($schema), [...$annotations, 'type', ...$keywords[$declaredType]])) {
                Assert::fail($ctx, 'unsupported schema fragment');
            }
        }
        if (\count($types) > 1) {
            return new ScalarUnionType(self::scalars($types, $ctx), null, $nullable);
        }

        return match ($types[0]) {
            'string' => new ScalarType('string', $nullable),
            'integer' => new ScalarType('int', $nullable),
            'number' => new ScalarType('number', $nullable),
            'boolean' => new ScalarType('bool', $nullable),
            'array' => new ListType($this->resolve(Assert::array($schema['items'] ?? null, "{$ctx} items"), $model, "{$ctx} items"), $nullable),
            default => Assert::fail($ctx, "unsupported type {$types[0]}"),
            'object' => new MapType(isset($schema['additionalProperties']) && \is_array($schema['additionalProperties']) ? $this->resolve($schema['additionalProperties'], $model, "{$ctx} values") : new MixedType(false), $nullable),
        };
    }

    /**
     * The type a definition names when it is used as a property's type.
     *
     * A definition whose type is defined through itself, directly or through other definitions, is refused and the cycle
     * named: it has no PHP type. An object is a type by its name alone, so a definition that lists itself is no cycle.
     */
    public function ofDefinition(string $name, Model $model): Type
    {
        if (isset($this->resolving[$name])) {
            Assert::fail("def {$name}", 'a reference cycle is not supported ('.implode(' -> ', [...array_keys($this->resolving), $name]).')');
        }

        $this->resolving[$name] = true;
        try {
            return $this->typeOf($name, $model);
        } finally {
            unset($this->resolving[$name]);
        }
    }

    /**
     * The type of a definition, following an alias to its target.
     */
    private function typeOf(string $name, Model $model): Type
    {
        $definition = $model->definition($name);
        if ($definition instanceof ObjectDefinition) {
            return new ObjectType($name, false);
        }
        if ($definition instanceof UnionDefinition) {
            return new UnionType($name, false);
        }
        if ($definition instanceof EnumDefinition) {
            return new EnumType($name, $definition->backing, false);
        }
        if ($definition instanceof PolyListDefinition) {
            return new PolyListType($definition->classes, false);
        }
        if ($definition instanceof AliasDefinition) {
            return null !== $definition->target ? $this->ofDefinition($definition->target, $model) : ($definition->type ?? Assert::fail("def {$name}", 'an alias has neither a type nor a target'));
        }
        if ($definition instanceof AnyDefinition) {
            return new MixedType(false);
        }

        return Assert::fail("def {$name}", 'cannot be used as a type');
    }
}
