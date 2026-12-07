<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tests\Unit\Schema;

use Ineersa\AcpSdk\Tools\Generator\Interpret\Interpreter;
use Ineersa\AcpSdk\Tools\Generator\Loader;
use Ineersa\AcpSdk\Tools\Generator\Model;
use Ineersa\AcpSdk\Tools\Generator\Model\EnumDefinition;
use Ineersa\AcpSdk\Tools\Generator\Model\ListType;
use Ineersa\AcpSdk\Tools\Generator\Model\MapType;
use Ineersa\AcpSdk\Tools\Generator\Model\ObjectDefinition;
use Ineersa\AcpSdk\Tools\Generator\Model\Property;
use Ineersa\AcpSdk\Tools\Generator\Model\UnionDefinition;
use Ineersa\AcpSdk\Tools\Generator\Model\UnionMember;
use Ineersa\AcpSdk\Tools\Generator\Support\Locations;
use PHPUnit\Framework\TestCase;

/**
 * The model the generator renders keeps apart what one flag used to carry: whether a property is required, whether
 * it accepts null, how it tolerates a bad value, and of what kind the member of a union is. The numbers are those of
 * the vendored schema, so a change to the schema or to how it is read shows here as a difference.
 */
final class GeneratorModelTest extends TestCase
{
    private static Model $model;

    /** @var array<string, Property> every property of every object definition, by "Definition.property" */
    private static array $properties;

    public function testAPropertyKeepsWhetherItIsRequiredApartFromWhetherItAcceptsNull(): void
    {
        $required = 0;
        $requiredNullable = [];
        $optional = 0;
        $optionalNullable = 0;
        $optionalNullableMeta = 0;
        foreach (self::properties() as $key => $property) {
            if ($property->required) {
                ++$required;
                if ($property->nullable) {
                    $requiredNullable[] = $key;
                }

                continue;
            }

            ++$optional;
            if ($property->nullable) {
                ++$optionalNullable;
                $optionalNullableMeta += (int) ('_meta' === $property->json);
            }
        }

        sort($requiredNullable);

        $this->assertSame(152, $required, 'required properties');
        $this->assertSame(['CancelRequestNotification.requestId', 'ElicitationRequestScope.requestId'], $requiredNullable, 'required properties that accept null');
        $this->assertSame(311, $optional, 'optional properties');
        $this->assertSame(270, $optionalNullable, 'optional properties that accept null');
        $this->assertSame(136, $optionalNullableMeta, 'of which the schema\'s _meta');

        // Required and not nullable: a request that cannot be made without it.
        $sessionId = self::property('PromptRequest', 'sessionId');
        $this->assertTrue($sessionId->required);
        $this->assertFalse($sessionId->nullable);

        // Optional and nullable: left out, it keeps its value; given as null, it clears it (the schema says so on this one).
        $title = self::property('SubagentUpdate', 'title');
        $this->assertFalse($title->required);
        $this->assertTrue($title->nullable);

        // Optional and not nullable: left out, it is not sent, and null is not a value it takes.
        $args = self::property('CreateTerminalRequest', 'args');
        $this->assertFalse($args->required);
        $this->assertFalse($args->nullable);

        // A required property that accepts null is neither: it is always written, and a null is what it says.
        $requestId = self::property('CancelRequestNotification', 'requestId');
        $this->assertTrue($requestId->required);
        $this->assertTrue($requestId->nullable);
    }

    public function testAPropertyKeepsTheThreeTolerancesApart(): void
    {
        $tolerant = 0;
        $skipInvalid = 0;
        $skipInvalidTolerant = 0;
        $defaultOnNull = 0;
        $defaultOnNullCollection = 0;
        $defaultOnNullTolerant = 0;
        $withDefault = 0;
        $withDefaultRequired = 0;
        foreach (self::properties() as $property) {
            $tolerant += (int) $property->tolerant;
            $withDefault += (int) $property->hasDefault;
            $withDefaultRequired += (int) ($property->hasDefault && $property->required);

            // A bad item is dropped from a list that otherwise stands.
            if ($property->skipInvalid) {
                ++$skipInvalid;
                $skipInvalidTolerant += (int) $property->tolerant;
                $this->assertInstanceOf(ListType::class, $property->type, 'a property that drops its invalid items is a list');
            }

            // A null, or a missing value, is the empty list or map.
            if ($property->defaultOnNull) {
                ++$defaultOnNull;
                $defaultOnNullTolerant += (int) $property->tolerant;
                $defaultOnNullCollection += (int) ($property->type instanceof ListType || $property->type instanceof MapType);
            }
        }

        $this->assertSame(281, $tolerant, 'properties that fall back on their default when invalid');
        $this->assertSame(21, $skipInvalid, 'properties that drop their invalid items');
        $this->assertSame(21, $skipInvalidTolerant, 'each of them also tolerates a bad value as a whole');
        $this->assertSame(14, $defaultOnNull, 'properties whose null or missing value is the empty one');
        $this->assertSame(14, $defaultOnNullCollection, 'each of them is a list or a map');
        $this->assertSame(0, $defaultOnNullTolerant, 'and none of them also falls back on a default when invalid');
        $this->assertSame(21, $withDefault, 'properties the schema gives a default');
        $this->assertSame(0, $withDefaultRequired, 'none of them required');
    }

    public function testAUnionKeepsTheKindOfEachMemberApart(): void
    {
        $kinds = [UnionMember::TAGGED => 0, UnionMember::UNTAGGED => 0, UnionMember::WILDCARD => 0];
        $withUntagged = [];
        $withWildcard = [];
        foreach (self::model()->definitions() as $name => $definition) {
            if (!$definition instanceof UnionDefinition) {
                continue;
            }

            foreach (self::model()->membersOf($name) as $member) {
                ++$kinds[$member->kind];
                if (UnionMember::UNTAGGED === $member->kind) {
                    $withUntagged[$name] = true;
                }
                if (UnionMember::WILDCARD === $member->kind) {
                    $withWildcard[$name] = true;
                }
            }
        }
        $withUntagged = array_keys($withUntagged);
        $withWildcard = array_keys($withWildcard);
        sort($withUntagged);
        sort($withWildcard);

        $this->assertSame([UnionMember::TAGGED => 53, UnionMember::UNTAGGED => 6, UnionMember::WILDCARD => 5], $kinds, 'members of every union, by kind');
        $this->assertSame(['AuthMethod', 'EmbeddedResourceResource', 'McpServer', 'MultiSelectItems', 'SetSessionConfigOptionRequest'], $withUntagged, 'unions with an untagged member');
        $this->assertSame(['CreateElicitationRequest', 'CreateElicitationResponse', 'ElicitationPropertySchema', 'MultiSelectItems', 'StateUpdate'], $withWildcard, 'unions with a wildcard member');

        // One union has both, in this order: the rule that tries an untagged member has to say which comes first.
        $this->assertSame(
            ['string', UnionMember::WILDCARD, UnionMember::UNTAGGED],
            array_map(static fn (UnionMember $member): string => $member->tag ?? $member->kind, self::model()->membersOf('MultiSelectItems')),
        );

        $sessionUpdate = array_map(static fn (UnionMember $member): string => (string) $member->tag, self::model()->membersOf('SessionUpdate'));
        $this->assertCount(19, $sessionUpdate);
        $this->assertSame('user_message_chunk', $sessionUpdate[0]);
        $this->assertSame('session_message_chunk', $sessionUpdate[18]);
    }

    public function testAnEnumKeepsItsBackingTypeAndWhetherAValueItDoesNotKnowIsAllowed(): void
    {
        $backing = [];
        foreach (self::model()->definitions() as $name => $definition) {
            if ($definition instanceof EnumDefinition) {
                $backing[$name] = [$definition->backing, $definition->open];
            }
        }
        $open = array_keys(array_filter($backing, static fn (array $enum): bool => $enum[1]));
        sort($open);
        $backing = array_map(static fn (array $enum): string => $enum[0], $backing);

        $this->assertCount(14, $backing);
        $this->assertSame(['ErrorCode'], array_keys($backing, 'int', true), 'the only int-backed enum');
        $this->assertSame(['CompactionStatus', 'ErrorCode', 'NoticeSeverity', 'SessionConfigOptionCategory', 'SystemPromptMode'], $open, 'enums that keep a value they do not know');
    }

    private static function model(): Model
    {
        self::$model ??= (new Interpreter())->interpret((new Loader())->load(Locations::SCHEMA_PATH, Locations::SOURCE_PATH));

        return self::$model;
    }

    /**
     * @return array<string, Property>
     */
    private static function properties(): array
    {
        if (isset(self::$properties)) {
            return self::$properties;
        }

        self::$properties = [];
        foreach (self::model()->definitions() as $name => $definition) {
            if ($definition instanceof ObjectDefinition) {
                foreach (self::model()->propertiesOf($name) as $property) {
                    self::$properties["{$name}.{$property->json}"] = $property;
                }
            }
        }

        return self::$properties;
    }

    private static function property(string $definition, string $json): Property
    {
        $property = self::properties()["{$definition}.{$json}"] ?? null;
        self::assertNotNull($property, "{$definition}.{$json} is a property of the schema");

        return $property;
    }
}
