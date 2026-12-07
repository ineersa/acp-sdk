<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator\Interpret;

use Ineersa\AcpSdk\Tools\Generator\Model;
use Ineersa\AcpSdk\Tools\Generator\Model\ObjectDefinition;
use Ineersa\AcpSdk\Tools\Generator\Model\Property;
use Ineersa\AcpSdk\Tools\Generator\Support\Assert;

/**
 * Builds the properties of an object definition.
 *
 * @internal
 */
final class ObjectInterpreter
{
    public function __construct(
        private readonly TypeResolver $types,
    ) {
    }

    /**
     * The properties of an object definition, with the properties of its alternative shapes folded in as optional.
     *
     * @return list<Property>
     */
    public function properties(string $name, ObjectDefinition $object, Model $model): array
    {
        $ctx = "def {$name}";
        $props = [];
        foreach ($object->schema as $jsonName => $schema) {
            $props[] = $this->property($jsonName, Assert::array($schema, $ctx), \in_array($jsonName, $object->required, true), "{$name}.{$jsonName}", $model);
        }
        $disc = $object->discriminator;
        foreach ($object->alternatives ?? [] as $i => $alternative) {
            $alternative = Assert::array($alternative, $ctx);
            $altCtx = "{$name} alternative {$i}";
            $sources = [];
            foreach (Assert::array($alternative['allOf'] ?? [], $altCtx) as $ref) {
                $sources[] = Assert::array($ref, $altCtx);
            }
            foreach (Assert::array($alternative['anyOf'] ?? [], $altCtx) as $nested) {
                $nested = Assert::array($nested, $altCtx);
                $nestedAll = Assert::array($nested['allOf'] ?? [], $altCtx);
                if (1 !== \count($nestedAll)) {
                    Assert::fail($altCtx, 'unsupported alternative');
                }
                $sources[] = Assert::array($nestedAll[0], $altCtx);
            }
            $inline = Assert::array($alternative['properties'] ?? [], $altCtx);
            if ([] === $sources && [] === $inline) {
                Assert::fail($altCtx, 'unsupported alternative');
            }
            foreach ($sources as $source) {
                $targetName = References::name($source);
                $target = $model->definitions()[$targetName] ?? Assert::fail($altCtx, "unknown {$targetName}");
                if (!$target instanceof ObjectDefinition || null !== $target->alternatives) {
                    Assert::fail($altCtx, "{$targetName} is not a plain object");
                }
                foreach ($this->properties($targetName, $target, $model) as $prop) {
                    // any single alternative makes the object valid, so its properties are optional
                    self::merge($props, $prop->asOptional());
                }
            }
            foreach ($inline as $jsonName => $schema) {
                if ($disc === $jsonName) {
                    continue;
                }
                self::merge($props, $this->property($jsonName, $schema, false, "{$name}.{$jsonName}", $model));
            }
        }

        return $props;
    }

    /**
     * @param array<string, mixed> $schema
     */
    public function property(string $jsonName, array $schema, bool $required, string $ctx, Model $model): Property
    {
        if (1 !== preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $jsonName) && '_meta' !== $jsonName) {
            Assert::fail($ctx, 'unsupported property name');
        }
        $type = $this->types->resolve($schema, $model, $ctx);

        return new Property(
            $jsonName,
            '_meta' === $jsonName ? 'meta' : $jsonName,
            $type,
            $required,
            $type->nullable,
            (bool) ($schema['x-deserialize-default-on-error'] ?? false),
            (bool) ($schema['x-deserialize-skip-invalid-items'] ?? false),
            (bool) ($schema['x-deserialize-default-on-null'] ?? false),
            $schema['default'] ?? null,
            \array_key_exists('default', $schema),
            trim((string) ($schema['description'] ?? '')),
        );
    }

    /**
     * Adds a property unless one with the same JSON name is already present.
     *
     * @param list<Property> $props
     */
    private static function merge(array &$props, Property $prop): void
    {
        foreach ($props as $existing) {
            if ($existing->json === $prop->json) {
                return;
            }
        }
        $props[] = $prop;
    }
}
