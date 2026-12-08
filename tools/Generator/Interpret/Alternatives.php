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
use Ineersa\AcpSdk\Tools\Generator\Support\Assert;

/**
 * What it takes for at least one of an object's alternative shapes to hold.
 *
 * Folding the alternatives into optional properties, as the object interpreter does, keeps every property and loses
 * the "at least one of them" the schema states: this reads it back for the renderer.
 *
 * @internal
 */
final class Alternatives
{
    /**
     * One list of JSON names per way to satisfy the alternatives, naming the members that must then all be there. An
     * object satisfies the alternatives when the members of at least one list are all there.
     *
     * The shapes an alternative names through allOf must all hold, and one of those it names through a nested anyOf:
     * each of those is a way of its own. The alternative's own required members count for each of its ways. An
     * alternative that requires nothing is a way that always holds.
     *
     * The renderer tests a member through the property of the class that reads it. A member that none of the properties
     * folded in declares has no reader, so the renderer passes over it and the way asks for less than the schema does;
     * no definition of the vendored schema requires such a member.
     *
     * @param array<array-key, mixed> $alternatives the alternative shapes as the schema declares them
     *
     * @return list<list<string>>
     */
    public static function requirements(array $alternatives, string $ctx, Model $model): array
    {
        $ways = [];
        foreach ($alternatives as $alternative) {
            $alternative = Assert::array($alternative, $ctx);
            $all = array_map(Assert::string(...), Assert::array($alternative['required'] ?? [], $ctx));
            $nested = [];
            foreach (Assert::array($alternative['allOf'] ?? [], $ctx) as $ref) {
                $all = [...$all, ...self::required(Assert::array($ref, $ctx), $ctx, $model)];
            }
            foreach (Assert::array($alternative['anyOf'] ?? [], $ctx) as $any) {
                $anyAll = Assert::array(Assert::array($any, $ctx)['allOf'] ?? [], $ctx);
                if (1 !== \count($anyAll)) {
                    Assert::fail($ctx, 'unsupported alternative');
                }
                $nested[] = self::required(Assert::array($anyAll[0], $ctx), $ctx, $model);
            }
            if ([] === $nested) {
                $ways[] = array_values(array_unique($all));

                continue;
            }
            foreach ($nested as $one) {
                $ways[] = array_values(array_unique([...$all, ...$one]));
            }
        }

        return $ways;
    }

    /**
     * The members a shape an alternative names through a reference requires.
     *
     * @param array<string, mixed> $ref
     *
     * @return list<string>
     */
    private static function required(array $ref, string $ctx, Model $model): array
    {
        $name = References::name($ref);
        $target = $model->definition($name);
        if (!$target instanceof ObjectDefinition || null !== $target->alternatives) {
            Assert::fail($ctx, "{$name} is not a plain object");
        }

        return $target->required;
    }

    private function __construct()
    {
    }
}
