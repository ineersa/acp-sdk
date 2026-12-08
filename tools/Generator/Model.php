<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator;

use Ineersa\AcpSdk\Tools\Generator\Interpret\Alternatives;
use Ineersa\AcpSdk\Tools\Generator\Interpret\ObjectInterpreter;
use Ineersa\AcpSdk\Tools\Generator\Interpret\TypeResolver;
use Ineersa\AcpSdk\Tools\Generator\Interpret\UnionInterpreter;
use Ineersa\AcpSdk\Tools\Generator\Model\AliasDefinition;
use Ineersa\AcpSdk\Tools\Generator\Model\Definition;
use Ineersa\AcpSdk\Tools\Generator\Model\ObjectDefinition;
use Ineersa\AcpSdk\Tools\Generator\Model\ObjectType;
use Ineersa\AcpSdk\Tools\Generator\Model\Property;
use Ineersa\AcpSdk\Tools\Generator\Model\Type;
use Ineersa\AcpSdk\Tools\Generator\Model\UnionDefinition;
use Ineersa\AcpSdk\Tools\Generator\Model\UnionMember;
use Ineersa\AcpSdk\Tools\Generator\Support\Assert;

/**
 * The schema classified into definitions: every definition, and on request the properties of an object or the
 * members of a union. Nothing is cached: they are interpreted again on every request, so a definition nobody asks
 * about is never interpreted beyond its classification, as in the old file.
 *
 * @internal
 */
final readonly class Model
{
    /**
     * The definition objects hold the schema's fragments as the schema declares them; the properties of an object and
     * the members of a union are checked and built whenever they are asked for.
     *
     * @param array<string, Definition> $definitions by name
     * @param list<string>              $direct      definitions referenced outside unions and alternative shapes
     */
    public function __construct(
        public readonly string $tag,
        private readonly array $definitions,
        private readonly array $direct,
        private readonly TypeResolver $types,
        private readonly ObjectInterpreter $objects,
        private readonly UnionInterpreter $unions,
    ) {
    }

    /**
     * @return array<string, Definition>
     */
    public function definitions(): array
    {
        return $this->definitions;
    }

    /**
     * The definition of the given name.
     */
    public function definition(string $name): Definition
    {
        return $this->definitions[$name] ?? Assert::fail("def {$name}", 'unknown $ref target');
    }

    /**
     * The definitions referenced outside unions and alternative shapes.
     *
     * @return list<string>
     */
    public function direct(): array
    {
        return $this->direct;
    }

    /**
     * Definitions that get a top-level class: the directly referenced ones plus the object targets of aliases.
     *
     * @return list<string>
     */
    public function rendered(): array
    {
        $names = $this->direct;
        foreach ($this->definitions as $name => $definition) {
            if ($definition instanceof AliasDefinition) {
                $type = $this->typeOf($name);
                if ($type instanceof ObjectType) {
                    $names[] = $type->class;
                }
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * The type a definition names when it is used as a property's type.
     */
    public function typeOf(string $name): Type
    {
        return $this->types->ofDefinition($name, $this);
    }

    /**
     * What it takes for at least one of an object's alternative shapes to hold (Alternatives::requirements): no lists
     * when the object has none.
     *
     * @return list<list<string>>
     */
    public function requirementsOf(string $name): array
    {
        $definition = $this->definition($name);

        return $definition instanceof ObjectDefinition && null !== $definition->alternatives
            ? Alternatives::requirements($definition->alternatives, "def {$name}", $this)
            : [];
    }

    /**
     * The properties of an object definition, with the properties of its alternative shapes folded in as optional.
     *
     * @return list<Property>
     */
    public function propertiesOf(string $object): array
    {
        $definition = $this->definition($object);
        if (!$definition instanceof ObjectDefinition) {
            Assert::fail("def {$object}", 'not an object');
        }

        return $this->objects->properties($object, $definition, $this);
    }

    /**
     * The members of a union, each with the properties its variant class declares.
     *
     * @return list<UnionMember>
     */
    public function membersOf(string $union): array
    {
        $definition = $this->definition($union);
        if (!$definition instanceof UnionDefinition) {
            Assert::fail("def {$union}", 'not a union');
        }

        return $this->unions->members($union, $definition, $this);
    }
}
