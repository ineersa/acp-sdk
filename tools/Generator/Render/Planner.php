<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator\Render;

use Ineersa\AcpSdk\Tools\Generator\Model\ClassType;
use Ineersa\AcpSdk\Tools\Generator\Model\EnumType;
use Ineersa\AcpSdk\Tools\Generator\Model\ListType;
use Ineersa\AcpSdk\Tools\Generator\Model\MapType;
use Ineersa\AcpSdk\Tools\Generator\Model\PolyListType;
use Ineersa\AcpSdk\Tools\Generator\Model\Property;
use Ineersa\AcpSdk\Tools\Generator\Model\Type;

/**
 * Decides what a generated file needs besides the class itself.
 *
 * @internal
 */
final class Planner
{
    /**
     * Classes referenced by the properties of a class living in a sub-namespace.
     *
     * @param list<Property> $props
     *
     * @return list<string>
     */
    public static function imports(array $props, ?string $extends): array
    {
        $classes = [];
        $collect = static function (Type $t) use (&$collect, &$classes): void {
            if ($t instanceof ClassType || $t instanceof EnumType) {
                $classes[] = $t->class;
            }
            if ($t instanceof PolyListType) {
                foreach ($t->classes as $class) {
                    $classes[] = $class;
                }
            }
            if ($t instanceof ListType) {
                $collect($t->item);
            }
            if ($t instanceof MapType) {
                $collect($t->value);
            }
        };
        foreach ($props as $prop) {
            $collect($prop->type);
        }
        if (null !== $extends) {
            $classes[] = $extends;
        }
        $classes = array_values(array_unique($classes));
        sort($classes);

        return array_map(static fn (string $class): string => 'Ineersa\\AcpSdk\\Schema\\'.$class, $classes);
    }

    /**
     * What a file needs to keep a null the peer wrote: the marker's class, when one of its properties holds it.
     *
     * @param list<Property> $props
     *
     * @return list<string>
     */
    public static function marker(array $props): array
    {
        return [] === array_filter($props, static fn (Property $p): bool => $p->keepsNull()) ? [] : ['Ineersa\\AcpSdk\\JsonNull'];
    }

    private function __construct()
    {
    }
}
