<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Schema;

use Ineersa\AcpSdk\JsonNull;
use Ineersa\AcpSdk\Schema\CancelRequestNotification;
use Ineersa\AcpSdk\Schema\SessionUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\SubagentUpdate;
use Ineersa\AcpSdk\Tests\Unit\Schema\Support\SchemaExamples;
use Ineersa\AcpSdk\Tools\Generator\Interpret\Interpreter;
use Ineersa\AcpSdk\Tools\Generator\Loader;
use Ineersa\AcpSdk\Tools\Generator\Model;
use Ineersa\AcpSdk\Tools\Generator\Model\ListType;
use Ineersa\AcpSdk\Tools\Generator\Model\ObjectDefinition;
use Ineersa\AcpSdk\Tools\Generator\Model\Property;
use Ineersa\AcpSdk\Tools\Generator\Model\ScalarType;
use Ineersa\AcpSdk\Tools\Generator\Model\UnionDefinition;
use Ineersa\AcpSdk\Tools\Generator\Render\Statements;
use Ineersa\AcpSdk\Tools\Generator\Support\Locations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An explicit null on the wire, where the schema lets a member be null: how it is sent, how it is read, and what
 * a reader of a decoded value has to know.
 */
final class JsonNullTest extends TestCase
{
    private const NAMESPACE = 'Ineersa\\AcpSdk\\Schema\\';

    /** @var array<class-string, list<Property>> by class, the properties of each generated class that has a constructor */
    private static array $properties;

    private static SchemaExamples $examples;

    public function testSendingAnOmittedMemberANullAndAValue(): void
    {
        // no `title` member: unchanged, as before
        $this->assertSame(['sessionUpdate' => 'subagent_update', 'sessionId' => 'sess_1'], (new SubagentUpdate(sessionId: 'sess_1'))->jsonSerialize());
        // null still means an omitted member
        $this->assertSame(['sessionUpdate' => 'subagent_update', 'sessionId' => 'sess_1'], (new SubagentUpdate(sessionId: 'sess_1', title: null))->jsonSerialize());
        // the marker is written as the null the peer is to read, which clears the title
        $this->assertSame(['sessionUpdate' => 'subagent_update', 'sessionId' => 'sess_1', 'title' => null], (new SubagentUpdate(sessionId: 'sess_1', title: JsonNull::VALUE))->jsonSerialize());
        $this->assertSame(['sessionUpdate' => 'subagent_update', 'sessionId' => 'sess_1', 'title' => 'docs'], (new SubagentUpdate(sessionId: 'sess_1', title: 'docs'))->jsonSerialize());
        // on the wire
        $this->assertSame('{"sessionUpdate":"subagent_update","sessionId":"sess_1","title":null}', json_encode(new SubagentUpdate(sessionId: 'sess_1', title: JsonNull::VALUE), \JSON_THROW_ON_ERROR));
    }

    public function testReadingWhatAPeerSent(): void
    {
        $omitted = SessionUpdate::fromArray(['sessionUpdate' => 'subagent_update', 'sessionId' => 'sess_1']);
        $cleared = SessionUpdate::fromArray(['sessionUpdate' => 'subagent_update', 'sessionId' => 'sess_1', 'title' => null]);
        $titled = SessionUpdate::fromArray(['sessionUpdate' => 'subagent_update', 'sessionId' => 'sess_1', 'title' => 'docs']);

        $this->assertInstanceOf(SubagentUpdate::class, $omitted);
        $this->assertInstanceOf(SubagentUpdate::class, $cleared);
        $this->assertInstanceOf(SubagentUpdate::class, $titled);
        $this->assertNull($omitted->title);
        $this->assertFalse($omitted->wasNull('title'));
        $this->assertSame(JsonNull::VALUE, $cleared->title);
        $this->assertTrue($cleared->wasNull('title'));
        $this->assertSame('docs', $titled->title);
        $this->assertFalse($titled->wasNull('title'));

        // `_meta` is a nullable property like any other
        $withMeta = SessionUpdate::fromArray(['sessionUpdate' => 'subagent_update', 'sessionId' => 'sess_1', '_meta' => null]);
        $this->assertInstanceOf(SubagentUpdate::class, $withMeta);
        $this->assertSame(JsonNull::VALUE, $withMeta->meta);
        $this->assertTrue($withMeta->wasNull('meta'));
    }

    public function testADecodedNullIsWrittenAgain(): void
    {
        $wire = ['sessionUpdate' => 'subagent_update', 'sessionId' => 'sess_1', 'title' => null, 'capabilities' => null, 'additionalDirectories' => null, '_meta' => null];

        $value = SessionUpdate::fromArray($wire);

        $this->assertSame($wire, $value->jsonSerialize());
        $this->assertSame($wire, json_decode((string) json_encode($value, \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR));
    }

    public function testARequiredMemberThatMayBeNullMustBeThere(): void
    {
        // it is the first parameter, and the value alone may be null, and is written
        $this->assertSame(['requestId' => 7], (new CancelRequestNotification(7))->jsonSerialize());
        $this->assertSame(['requestId' => null], (new CancelRequestNotification(requestId: null))->jsonSerialize());
        $this->assertSame(['requestId' => null], CancelRequestNotification::fromArray(['requestId' => null])->jsonSerialize());
        $this->assertTrue(CancelRequestNotification::fromArray(['requestId' => null])->wasNull('requestId'));
        $this->assertFalse(CancelRequestNotification::fromArray(['requestId' => 7])->wasNull('requestId'));

        // the member may not be missing: the schema requires it
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('CancelRequestNotification.requestId is required.');
        CancelRequestNotification::fromArray([]);
    }

    public function testTheRequiredMemberHasNoDefault(): void
    {
        $this->expectException(\ArgumentCountError::class);

        /** @var list<mixed> $arguments the constructor's, here none */
        $arguments = [];
        $built = new CancelRequestNotification(...$arguments);

        $this->fail('It was built: '.json_encode($built, \JSON_THROW_ON_ERROR));
    }

    /**
     * No property of the schema of tag v1.35.0 is required, may be null and has a default for null at once, so the
     * guard of the required member is pinned on one built by hand: a member that has a default for null is not
     * demanded when it is missing, as for any other property.
     */
    public function testTheGuardOfARequiredMemberDemandsItUnlessItHasADefaultForNull(): void
    {
        $render = static fn (bool $defaultOnNull): string => Statements::parse(
            new Property('items', 'items', new ListType(new ScalarType('string')), true, true, false, false, $defaultOnNull, [], true, ''),
            'Example.items',
        );

        $this->assertStringContainsString("throw new \\InvalidArgumentException('Example.items is required.')", $render(false));
        $this->assertStringNotContainsString('Example.items is required.', $render(true));
    }

    public function testWasNullRefusesAPropertyThatIsNotNullable(): void
    {
        $update = SessionUpdate::fromArray(['sessionUpdate' => 'subagent_update', 'sessionId' => 'sess_1']);
        $this->assertInstanceOf(SubagentUpdate::class, $update);

        // a property the class has, which may not be null
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('sessionId is not a nullable property of Ineersa\AcpSdk\Schema\SessionUpdate\SubagentUpdate.');

        $update->wasNull('sessionId');
    }

    public function testWasNullRefusesANameTheClassDoesNotHave(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('nope is not a nullable property of Ineersa\AcpSdk\Schema\CancelRequestNotification.');

        (new CancelRequestNotification(requestId: 7))->wasNull('nope');
    }

    public function testAClassWithoutANullablePropertyHasNoWasNull(): void
    {
        // With no nullable property, there is nothing for wasNull() to answer of. The classes the schema of tag
        // v1.35.0 gives without one are pinned here, so that a re-pin is seen.
        $without = [];
        foreach (self::properties() as $class => $properties) {
            if ([] === array_filter($properties, static fn (Property $p): bool => $p->nullable)) {
                $without[] = $class;
                $this->assertFalse(method_exists($class, 'wasNull'), "{$class} has a wasNull() it has nothing to answer.");
            }
        }

        sort($without);
        $this->assertSame([
            self::NAMESPACE.'CompactionCapabilities',
            self::NAMESPACE.'ElicitationPropertySchema\Other',
            self::NAMESPACE.'Error',
            self::NAMESPACE.'MultiSelectItems\Other',
            self::NAMESPACE.'NoticeCapabilities',
            self::NAMESPACE.'RequestPermissionOutcome\Cancelled',
            self::NAMESPACE.'StateUpdate\Other',
        ], $without);
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('classesWithANullableProperty')]
    public function testEveryNullablePropertyOfEveryClassKeepsAWireNull(string $class): void
    {
        $properties = self::properties()[$class];
        $data = self::example($class);
        $nullable = array_filter($properties, static fn (Property $p): bool => $p->nullable);
        $this->assertNotSame([], $nullable);

        foreach ($nullable as $property) {
            $data[$property->json] = null;
        }

        $value = $class::fromArray($data);

        foreach ($nullable as $property) {
            $actual = (new \ReflectionProperty($value, $property->name))->getValue($value);
            if ($property->required) {
                // the one kind that is always written: there, a null is the null the peer wrote
                $this->assertNull($actual, "{$class}::\${$property->name}");
            } else {
                $this->assertSame(JsonNull::VALUE, $actual, "{$class}::\${$property->name}");
            }
            $this->assertTrue((new \ReflectionMethod($value, 'wasNull'))->invoke($value, $property->name), "{$class}::wasNull('{$property->name}')");
        }

        $this->assertInstanceOf(\JsonSerializable::class, $value);
        $written = $value->jsonSerialize();
        foreach ($nullable as $property) {
            $this->assertArrayHasKey($property->json, $written, "{$class}: the member {$property->json} is written");
            $this->assertNull($written[$property->json], "{$class}: the member {$property->json} is written as null");
        }
    }

    /**
     * A null the peer wrote on a property that may be omitted, may not be null and has no default for null is
     * read as before: an omitted member. A property that defaults on null is not this test's.
     *
     * @param class-string $class
     * @param list<string> $json  the JSON names of its such properties
     */
    #[DataProvider('classesWithAPropertyThatMayBeOmittedButNotBeNull')]
    public function testAPropertyThatMayBeOmittedButNotBeNullReadsAWireNullAsBefore(string $class, array $json): void
    {
        $data = self::example($class);
        $omittable = array_filter(self::properties()[$class], static fn (Property $p): bool => \in_array($p->json, $json, true));
        $this->assertSame($json, array_map(static fn (Property $p): string => $p->json, array_values($omittable)));
        foreach ($omittable as $property) {
            // one at a time: a null on several members at once can take more away than the members, as when both scope
            // members of an elicitation variant are null, which leaves it with no scope
            $data = self::example($class);
            $data[$property->json] = null;
            $value = $class::fromArray($data);
            $this->assertNull((new \ReflectionProperty($value, $property->name))->getValue($value), "{$class}::\${$property->name}");
        }

        $value = $class::fromArray(self::example($class));
        // where the class has wasNull(), for a nullable property of its own, the name is refused
        foreach (method_exists($value, 'wasNull') ? $omittable : [] as $property) {
            $refusal = null;
            try {
                $value->wasNull($property->name);
            } catch (\InvalidArgumentException $e) {
                $refusal = $e->getMessage();
            }
            $this->assertSame($property->name.' is not a nullable property of '.$class.'.', $refusal, "{$class}::wasNull('{$property->name}') is refused");
        }
    }

    /**
     * What the schema of tag v1.35.0 gives: the counts are pinned so that a re-pin is seen.
     */
    public function testTheCensusOfTheGeneratedClasses(): void
    {
        $withMarker = $plain = $required = [];
        foreach (self::properties() as $class => $properties) {
            foreach ($properties as $property) {
                if ($property->required && $property->nullable) {
                    $required[] = $class.'::$'.$property->name;
                } elseif ($property->keepsNull()) {
                    $withMarker[] = $class.'::$'.$property->name;
                } elseif (!$property->required) {
                    $plain[] = $class.'::$'.$property->name;
                }
            }
        }

        $this->assertCount(296, $withMarker);
        $this->assertCount(150, array_unique(array_map(static fn (string $p): string => substr($p, 0, (int) strpos($p, '::$')), $withMarker)));
        $this->assertCount(150, array_filter($withMarker, static fn (string $p): bool => str_ends_with($p, '::$meta')));
        $this->assertCount(44, $plain);
        $this->assertSame([self::NAMESPACE.'CancelRequestNotification::$requestId'], $required);
    }

    /**
     * The constructor says what the model says: the type of each parameter, its default, and what a null means.
     *
     * @param class-string $class
     */
    #[DataProvider('classesWithANullableProperty')]
    public function testEveryNullableParameterAdmitsTheMarkerAndSaysSo(string $class): void
    {
        $constructor = (new \ReflectionClass($class))->getConstructor();
        $this->assertNotNull($constructor);
        $doc = (string) $constructor->getDocComment();
        $parameters = [];
        foreach ($constructor->getParameters() as $parameter) {
            $parameters[$parameter->getName()] = $parameter;
        }

        foreach (self::properties()[$class] as $property) {
            $label = "{$class}::\${$property->name}";
            $parameter = $parameters[$property->name] ?? null;
            $this->assertNotNull($parameter, "{$label} is a constructor parameter");
            $type = $parameter->getType();
            $this->assertNotNull($type, $label);
            // the generated code has named types and unions; an intersection, which it has none of, names nothing here
            $names = match (true) {
                $type instanceof \ReflectionNamedType => [$type->getName()],
                $type instanceof \ReflectionUnionType => array_map(static fn (\ReflectionType $t): string => $t instanceof \ReflectionNamedType ? $t->getName() : $t::class, $type->getTypes()),
                default => [],
            };
            // the `@param` line of the property, when it has one: a property whose tag would say nothing beyond
            // the native type has none
            $tags = (int) preg_match('/@param(?<hint>[^\n]*?)\s+\$'.$property->name.'\b(?![A-Za-z0-9_])[^\n]*/', $doc, $tag);

            if ($property->keepsNull()) {
                $this->assertContains(JsonNull::class, $names, "{$label} is typed with the marker");
                $this->assertContains('null', $names, "{$label} is typed with null");
                $this->assertTrue($parameter->isDefaultValueAvailable() && null === $parameter->getDefaultValue(), "{$label} defaults to null, an omitted member");
                $this->assertSame(1, $tags, "{$label} has a @param tag");
                $this->assertTrue('' === trim($tag['hint']) || str_ends_with(trim($tag['hint']), '|JsonNull|null'), "{$label} is documented with the marker: {$tag['hint']}");
                $this->assertStringContainsString('A `null` the peer wrote is kept as `JsonNull::VALUE` and written back as `null`.', $tag[0], "{$label} says what a null means");
            } else {
                $this->assertNotContains(JsonNull::class, $names, "{$label} is not typed with the marker");
                $this->assertThat($tags, $this->logicalOr($this->identicalTo(0), $this->identicalTo(1)));
                $this->assertSame(0, preg_match('/JsonNull/', $tag[0] ?? ''), "{$label} is not documented with the marker");
            }

            if ($property->required && $property->nullable) {
                $this->assertFalse($parameter->isDefaultValueAvailable(), "{$label} is required: no default");
                // what a null means is said on this kind too
                $this->assertSame(1, $tags, "{$label} has a @param tag");
                $this->assertStringContainsString('A `null` is allowed and is written as `null`: the member itself is required.', $tag[0], "{$label} says what a null means");
            }
        }
    }

    /**
     * Every generated class with a nullable property.
     *
     * @return iterable<string, array{class-string}>
     */
    public static function classesWithANullableProperty(): iterable
    {
        foreach (self::properties() as $class => $properties) {
            if ([] !== array_filter($properties, static fn (Property $p): bool => $p->nullable)) {
                yield $class => [$class];
            }
        }
    }

    /**
     * Every generated class with a property that may be omitted, may not be null and has no default for null,
     * with the JSON names of these.
     *
     * @return iterable<string, array{class-string, list<string>}>
     */
    public static function classesWithAPropertyThatMayBeOmittedButNotBeNull(): iterable
    {
        foreach (self::properties() as $class => $properties) {
            $json = array_map(static fn (Property $p): string => $p->json, array_filter($properties, static fn (Property $p): bool => !$p->required && !$p->nullable && !$p->defaultOnNull));
            if ([] !== $json) {
                yield $class => [$class, array_values($json)];
            }
        }
    }

    /**
     * @param class-string $class
     *
     * @return array<string, mixed>
     */
    private static function example(string $class): array
    {
        self::$examples ??= new SchemaExamples(Loader::readJson(Locations::SCHEMA_PATH));
        $name = substr($class, \strlen(self::NAMESPACE));
        $cut = strpos($name, '\\');
        $example = false === $cut ? self::$examples->objectExample($name) : self::$examples->unionMemberExample(substr($name, 0, $cut), self::memberIndex(substr($name, 0, $cut), substr($name, $cut + 1)));

        $decoded = json_decode((string) json_encode($example, \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR);
        // the example is built from the required members alone, and an elicitation variant also needs a member of the
        // alternatives folded into it, which none of its own members requires: one of each is added, as a caller has to
        // give one, so that a null on one leaves the other
        if (str_starts_with($name, 'CreateElicitationRequest\\')) {
            $decoded['sessionId'] ??= 'session';
            $decoded['requestId'] ??= 7;
        }

        return $decoded;
    }

    private static function memberIndex(string $union, string $variant): int
    {
        foreach (self::model()->membersOf($union) as $index => $member) {
            if ($member->variant === $variant) {
                return $index;
            }
        }

        throw new \LogicException("{$union} has no variant {$variant}.");
    }

    /**
     * The properties of every generated class that has a constructor, read from the model and not from the
     * generated code, so that the two are compared.
     *
     * @return array<class-string, list<Property>>
     */
    private static function properties(): array
    {
        if (isset(self::$properties)) {
            return self::$properties;
        }
        $properties = [];
        foreach (self::model()->rendered() as $name) {
            $definition = self::model()->definition($name);
            if ($definition instanceof ObjectDefinition) {
                /** @var class-string $class */
                $class = self::NAMESPACE.$name;
                $properties[$class] = self::model()->propertiesOf($name);
            } elseif ($definition instanceof UnionDefinition) {
                foreach (self::model()->membersOf($name) as $member) {
                    /** @var class-string $class */
                    $class = self::NAMESPACE.$name.'\\'.$member->variant;
                    $properties[$class] = $member->properties;
                }
            }
        }

        return self::$properties = $properties;
    }

    private static function model(): Model
    {
        /** @var Model|null $model */
        static $model;

        return $model ??= (new Interpreter())->interpret((new Loader())->load(Locations::SCHEMA_PATH, Locations::SOURCE_PATH));
    }
}
