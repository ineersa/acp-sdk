<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator\Render;

use Ineersa\AcpSdk\Tools\Generator\Model;
use Ineersa\AcpSdk\Tools\Generator\Model\ClassType;
use Ineersa\AcpSdk\Tools\Generator\Model\EnumType;
use Ineersa\AcpSdk\Tools\Generator\Model\ListType;
use Ineersa\AcpSdk\Tools\Generator\Model\MapType;
use Ineersa\AcpSdk\Tools\Generator\Model\MixedType;
use Ineersa\AcpSdk\Tools\Generator\Model\ObjectDefinition;
use Ineersa\AcpSdk\Tools\Generator\Model\ObjectType;
use Ineersa\AcpSdk\Tools\Generator\Model\PolyListType;
use Ineersa\AcpSdk\Tools\Generator\Model\Property;
use Ineersa\AcpSdk\Tools\Generator\Model\ScalarType;
use Ineersa\AcpSdk\Tools\Generator\Model\ScalarUnionType;
use Ineersa\AcpSdk\Tools\Generator\Model\Type;
use Ineersa\AcpSdk\Tools\Generator\Model\UnionDefinition;
use Ineersa\AcpSdk\Tools\Generator\Model\UnionType;
use Ineersa\AcpSdk\Tools\Generator\Support\Assert;
use Ineersa\AcpSdk\Tools\Generator\Support\Text;

/**
 * Turns a type of the model into the PHP that declares it, checks a value against it, and serialises it.
 *
 * @internal
 */
final class Types
{
    private const array CHECKS = ['string' => '\is_string', 'int' => '\is_int', 'float' => '\is_float', 'bool' => '\is_bool', 'array' => '\is_array'];

    private const array NAMES = ['string' => 'a string', 'int' => 'an integer', 'number' => 'a number', 'bool' => 'a boolean', 'array' => 'an array'];

    /**
     * Properties whose member may be left out come last, so that constructor arguments stay positional.
     *
     * @param list<Property> $props
     *
     * @return list<Property>
     */
    public static function orderedProps(array $props): array
    {
        return array_values([...array_filter($props, static fn (Property $p): bool => !$p->omittable()),
            ...array_filter($props, static fn (Property $p): bool => $p->omittable()),
        ]);
    }

    public static function nativeType(Property $p): string
    {
        $type = self::php($p->type);
        if (!$p->optional() || 'mixed' === $type) {
            return $type;
        }
        if ($p->keepsNull()) {
            // null is an omitted member and JsonNull::VALUE an explicit one: no `?` shorthand says both. Null comes
            // last, as php-cs-fixer orders a union type.
            return $type.'|JsonNull|null';
        }

        // `?` cannot prefix a union type
        return str_contains($type, '|') ? $type.'|null' : '?'.$type;
    }

    /**
     * The PHP type of a value of the given type.
     */
    public static function php(Type $t): string
    {
        return match (true) {
            $t instanceof ScalarType => match ($t->name) {
                'string' => 'string', 'int' => 'int', 'bool' => 'bool', 'number' => 'int|float',
                default => Assert::fail('type', "unsupported scalar type {$t->name}"),
            },
            $t instanceof MixedType => 'mixed',
            $t instanceof ListType, $t instanceof MapType, $t instanceof PolyListType => 'array',
            $t instanceof ClassType => $t->class,
            $t instanceof EnumType => $t->class.'|'.$t->backing,
            $t instanceof ScalarUnionType => implode('|', $t->types),
            default => Assert::fail('type', 'unsupported'),
        };
    }

    /**
     * The PHPStan type of a value of the given type, which is more precise than the PHP type.
     */
    public static function doc(Type $t): string
    {
        return match (true) {
            $t instanceof ListType => 'list<'.self::doc($t->item).'>',
            $t instanceof MapType => 'array<string, '.self::doc($t->value).'>',
            $t instanceof PolyListType => 'list<'.implode('|', $t->classes).'>',
            $t instanceof ScalarUnionType => implode('|', array_map(static fn (string $type): string => 'array' === $type ? (null !== $t->itemCheck ? 'list<string>' : 'array<mixed>') : $type, $t->types)),
            default => self::php($t),
        };
    }

    /**
     * The `@param` tag of a property, when its type or its description has something to say beyond the native type.
     *
     * @return array{hint: string, var: string, desc: string}|null
     */
    public static function paramTag(Property $p): ?array
    {
        $notes = [];
        if ($p->hasDefault) {
            $notes[] = 'Default: `'.json_encode($p->default).'`.';
        }
        if ($p->skipInvalid) {
            $notes[] = $p->optional()
                ? 'Invalid items are dropped; an invalid array is treated as absent.'
                : 'Invalid items are dropped; an invalid array becomes an empty list.';
        } elseif ($p->tolerant) {
            $notes[] = 'Invalid values are treated as absent.';
        }
        if ($p->defaultOnNull) {
            $notes[] = ($p->optional() ? '`null` is treated as ' : '`null` or a missing value is treated as ').($p->type instanceof MapType ? 'an empty map' : 'an empty list').'.';
        }
        if ($p->keepsNull()) {
            $notes[] = 'A `null` the peer wrote is kept as `JsonNull::VALUE` and written back as `null`.';
        }
        if ($p->required && $p->nullable) {
            $notes[] = 'A `null` is allowed and is written as `null`: the member itself is required.';
        }
        $text = trim(Text::collapse($p->description));
        if ([] !== $notes) {
            $text = '' === $text ? implode(' ', $notes) : (preg_match('/[.!?]$/', $text) ? $text : $text.'.').' '.implode(' ', $notes);
        }

        $suffix = match (true) {
            !$p->optional() || $p->type instanceof MixedType => '',
            $p->keepsNull() => '|JsonNull|null',
            default => '|null',
        };
        $type = self::doc($p->type).$suffix;
        // a list or a map is documented more precisely than the native `array`
        $sameType = self::php($p->type).$suffix === $type;
        $tag = ['hint' => $sameType ? '' : $type, 'var' => '$'.$p->name, 'desc' => Text::annotationDesc($text)];

        return '' === $tag['desc'] && '' === $tag['hint'] ? null : $tag;
    }

    /**
     * Expression that tells whether a value is of the given scalar, enum or scalar-union type.
     */
    public static function checkExpr(Type $t, string $v): string
    {
        if ($t instanceof ScalarUnionType) {
            $checks = [];
            foreach ($t->types as $type) {
                // an array member validates its items, e.g. a list of strings
                $checks[] = 'array' === $type && null !== $t->itemCheck
                    ? "(\\is_array({$v}) && array_is_list({$v}) && !\\in_array(false, array_map('{$t->itemCheck}', {$v}), true))"
                    : self::checkExpr(new ScalarType($type), $v);
            }

            return 1 === \count($checks) ? $checks[0] : '('.implode(' || ', $checks).')';
        }
        $type = $t instanceof EnumType ? $t->backing : ($t instanceof ScalarType ? $t->name : Assert::fail('type', 'unsupported'));

        // JSON Schema integers may arrive as integral floats such as 1.0
        return match ($type) {
            'number' => "(\\is_int({$v}) || \\is_float({$v}))",
            'int' => "(\\is_int({$v}) || (\\is_float({$v}) && floor({$v}) === {$v} && \\PHP_INT_MIN <= {$v} && {$v} <= \\PHP_INT_MAX))",
            default => self::CHECKS[$type]."({$v})",
        };
    }

    /**
     * Expression that gives a checked value of the given type its PHP value.
     */
    public static function valueExpr(Type $t, string $v): string
    {
        if ($t instanceof EnumType) {
            // int-backed enums may receive an integral float such as 1.0
            return 'int' === $t->backing ? "({$t->class}::tryFrom((int) {$v}) ?? (int) {$v})" : "({$t->class}::tryFrom({$v}) ?? {$v})";
        }
        if ($t instanceof ScalarUnionType) {
            // an integral float accepted for an integer member such as 1.0 becomes an int; with a number member floats stay as they are

            return \in_array('float', $t->types, true) || !\in_array('int', $t->types, true) ? $v : "(\\is_float({$v}) ? (int) {$v} : {$v})";
        }

        return $t instanceof ScalarType && 'int' === $t->name ? "(int) {$v}" : $v;
    }

    /**
     * What a value of the given type was expected to be, for an error message.
     */
    public static function expected(Type $t): string
    {
        if ($t instanceof ScalarUnionType) {
            // int and float together are described as a number, as in the schema
            $types = array_diff($t->types, ['int', 'float']);
            if ([] !== array_diff($t->types, $types)) {
                $types[] = 'number';
            }

            return 'one of: '.implode(', ', array_map(static fn (string $type): string => self::NAMES[$type], $types));
        }

        return self::NAMES[$t instanceof EnumType ? $t->backing : ($t instanceof ScalarType ? $t->name : Assert::fail('type', 'unsupported'))];
    }

    public static function failExpr(string $message): string
    {
        return 'throw new \\InvalidArgumentException('.var_export($message, true).')';
    }

    /**
     * Replaces the first placeholder of an expression with the read expression, the rest with $v.
     */
    public static function first(string $expr, string $read): string
    {
        [$head, $tail] = explode('§', $expr, 2) + [1 => ''];

        return $head.$read.str_replace('§', '$v', $tail);
    }

    /**
     * Expression that gives the JSON of a value of the given type.
     */
    public static function serializeExpr(Type $t, string $e, Model $model): string
    {
        if ($t instanceof ScalarType || $t instanceof MixedType || $t instanceof ScalarUnionType) {
            return $e;
        }
        if ($t instanceof EnumType) {
            return "({$e} instanceof {$t->class} ? {$e}->value : {$e})";
        }
        if ($t instanceof ClassType) {
            return "{$e}->jsonSerialize()";
        }
        if ($t instanceof ListType) {
            return self::needsMapping($t->item) ? self::map($t->item, $e, $model) : $e;
        }
        if ($t instanceof MapType) {
            // an empty map must serialize as {} rather than [], hence the object cast
            return '(object) '.(self::needsMapping($t->value) ? self::map($t->value, $e, $model) : $e);
        }
        if ($t instanceof PolyListType) {
            return 'array_map(static fn ('.implode('|', $t->classes).' $item): '.implode('|', array_unique(array_map(static fn (string $class): string => self::serializeType($class, $model), $t->classes)))." => \$item->jsonSerialize(), {$e})";
        }

        return Assert::fail('type', 'unsupported');
    }

    /**
     * Whether the items or values need mapping to become JSON.
     */
    private static function needsMapping(Type $t): bool
    {
        return $t instanceof EnumType || $t instanceof ClassType;
    }

    /**
     * Return type of the jsonSerialize() method of a generated class, as declared where the class is nested.
     */
    private static function serializeType(string $class, Model $model): string
    {
        $info = $model->definitions()[$class] ?? Assert::fail($class, 'unknown class');
        if ($info instanceof UnionDefinition) {
            // the abstract base declares no jsonSerialize() of its own, so the call resolves through JsonSerializable
            return 'array|\\stdClass';
        }
        if (!$info instanceof ObjectDefinition) {
            Assert::fail($class, 'cannot be serialized');
        }
        // without a property that is always written the serialized object may be empty, and an empty one is a stdClass
        $optional = array_filter($model->propertiesOf($class), static fn (Property $p): bool => !$p->omittable());

        return [] === $optional ? 'array|\\stdClass' : 'array';
    }

    private static function map(Type $t, string $e, Model $model): string
    {
        $returns = match (true) {
            $t instanceof EnumType => $t->backing,
            $t instanceof ObjectType => self::serializeType($t->class, $model),
            $t instanceof UnionType => 'array|\\stdClass',
            default => Assert::fail('type', 'unsupported'),
        };

        $body = self::serializeExpr($t, '$item', $model);
        // an arrow function body needs no parentheses around a ternary
        if ($t instanceof EnumType) {
            $body = substr($body, 1, -1);
        }

        return 'array_map(static fn ('.self::php($t)." \$item): {$returns} => {$body}, {$e})";
    }

    private function __construct()
    {
    }
}
