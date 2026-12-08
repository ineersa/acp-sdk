<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator\Interpret;

use Ineersa\AcpSdk\Tools\Generator\Model;
use Ineersa\AcpSdk\Tools\Generator\Model\Names;
use Ineersa\AcpSdk\Tools\Generator\Model\ObjectDefinition;
use Ineersa\AcpSdk\Tools\Generator\Model\Property;
use Ineersa\AcpSdk\Tools\Generator\Model\UnionDefinition;
use Ineersa\AcpSdk\Tools\Generator\Model\UnionMember;
use Ineersa\AcpSdk\Tools\Generator\Support\Assert;

/**
 * Describes the members of a tagged or untagged union.
 *
 * @internal
 */
final class UnionInterpreter
{
    public function __construct(
        private readonly ObjectInterpreter $objects,
    ) {
    }

    /**
     * @return list<UnionMember>
     */
    public function members(string $name, UnionDefinition $union, Model $model): array
    {
        $disc = $union->discriminator;
        $members = [];
        foreach (Assert::array($union->members, "def {$name}") as $i => $member) {
            $member = Assert::array($member, "def {$name}");
            $ctx = "{$name} member {$i}";
            $props = Assert::array($member['properties'] ?? [], $ctx);
            $required = array_map(Assert::string(...), Assert::array($member['required'] ?? [], $ctx));
            $unknown = array_diff(array_keys($member), ['type', 'title', 'description', 'properties', 'required', 'allOf', 'anyOf', 'not', 'additionalProperties', 'unevaluatedProperties']);
            if ([] !== $unknown) {
                Assert::fail($ctx, 'unsupported member keys '.implode(', ', $unknown));
            }
            // an open member keeps properties outside the schema verbatim
            $additional = false;
            foreach (['additionalProperties', 'unevaluatedProperties'] as $keyword) {
                if (\array_key_exists($keyword, $member)) {
                    if (true !== $member[$keyword]) {
                        Assert::fail($ctx, "unsupported {$keyword}");
                    }
                    $additional = true;
                }
            }

            $tagSchema = null !== $disc && isset($props[$disc]) && \is_array($props[$disc]) ? $props[$disc] : null;
            $kind = UnionMember::UNTAGGED;
            $tag = null;
            if (null !== $tagSchema && \array_key_exists('const', $tagSchema)) {
                $kind = UnionMember::TAGGED;
                $tag = Assert::string($tagSchema['const'], "{$ctx} tag");
            } elseif (null !== $tagSchema && ('string' === ($tagSchema['type'] ?? null))) {
                $kind = UnionMember::WILDCARD;
            }

            $payload = null;
            $payloadDefinition = null;
            $allOf = Assert::array($member['allOf'] ?? [], $ctx);
            if ([] !== $allOf) {
                if (1 !== \count($allOf)) {
                    Assert::fail($ctx, 'unsupported member payload');
                }
                $payload = References::name(Assert::array($allOf[0], $ctx));
                $payloadDefinition = $model->definitions()[$payload] ?? null;
                if (!$payloadDefinition instanceof ObjectDefinition) {
                    Assert::fail($ctx, "payload {$payload} is not a plain object");
                }
            }

            $memberProps = [];
            foreach (Assert::array($union->common, "def {$name}") as $jsonName => $schema) {
                if ($disc === $jsonName) {
                    continue;
                }
                $memberProps[] = $this->objects->property($jsonName, Assert::array($schema, $ctx), \in_array($jsonName, $union->commonRequired, true), "{$name}.{$jsonName}", $model);
            }
            if (null !== $payloadDefinition) {
                foreach ($this->objects->properties($payload, $payloadDefinition, $model) as $prop) {
                    Property::addUnlessNamed($memberProps, $prop);
                }
            }
            $alternatives = [];
            foreach (Assert::array($member['anyOf'] ?? [], $ctx) as $nested) {
                $nested = Assert::array($nested, $ctx);
                $nestedAll = Assert::array($nested['allOf'] ?? [], $ctx);
                if (1 !== \count($nestedAll)) {
                    Assert::fail($ctx, 'unsupported member alternatives');
                }
                $targetName = References::name(Assert::array($nestedAll[0], $ctx));
                $target = $model->definitions()[$targetName] ?? null;
                if (!$target instanceof ObjectDefinition) {
                    Assert::fail($ctx, "alternative {$targetName} is not a plain object");
                }
                $alternatives[] = $targetName;
                // alternative shapes are optional: any one of them makes the member valid
                foreach ($this->objects->properties($targetName, $target, $model) as $prop) {
                    Property::addUnlessNamed($memberProps, $prop->asOptional());
                }
            }
            foreach ($props as $jsonName => $schema) {
                if ($disc === $jsonName && UnionMember::WILDCARD !== $kind) {
                    continue;
                }
                $memberProps[] = $this->objects->property($jsonName, UnionMember::WILDCARD === $kind && $disc === $jsonName ? ['type' => 'string'] : $schema, \in_array($jsonName, $required, true), "{$name}.{$jsonName}", $model);
            }

            // what it takes for at least one of the alternatives folded in to hold: the payload's, or the member's own
            $ofPayload = null !== $payloadDefinition ? Alternatives::requirements($payloadDefinition->alternatives ?? [], "{$ctx} payload {$payload}", $model) : [];
            $own = Alternatives::requirements(Assert::array($member['anyOf'] ?? [], $ctx), $ctx, $model);
            if ([] !== $ofPayload && [] !== $own) {
                // the schema would need both to hold, each with alternatives of its own: one list of ways cannot say that
                Assert::fail($ctx, 'a payload and a member that both fold alternatives in is not supported');
            }
            $requirements = [...$ofPayload, ...$own];

            $members[] = new UnionMember(
                $kind,
                $tag,
                $payload,
                $additional,
                $payloadDefinition->description ?? $union->description,
                $memberProps,
                $alternatives,
                Names::variant($kind, $tag ?? '', $member, $payload, $disc, $ctx),
                $requirements,
            );
        }

        $names = array_map(static fn (UnionMember $member): string => $member->variant, $members);
        if (\count($names) !== \count(array_unique($names))) {
            Assert::fail("def {$name}", 'duplicate variant names');
        }

        return $members;
    }
}
