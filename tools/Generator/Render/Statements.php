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
use Ineersa\AcpSdk\Tools\Generator\Model\MixedType;
use Ineersa\AcpSdk\Tools\Generator\Model\Names;
use Ineersa\AcpSdk\Tools\Generator\Model\ObjectType;
use Ineersa\AcpSdk\Tools\Generator\Model\PolyListType;
use Ineersa\AcpSdk\Tools\Generator\Model\Property;
use Ineersa\AcpSdk\Tools\Generator\Model\ScalarType;
use Ineersa\AcpSdk\Tools\Generator\Model\ScalarUnionType;
use Ineersa\AcpSdk\Tools\Generator\Model\Type;
use Ineersa\AcpSdk\Tools\Generator\Support\Assert;
use Ineersa\AcpSdk\Tools\Generator\Support\Text;

/**
 * Renders the statements by which a generated fromArray() reads a property.
 *
 * @internal
 */
final class Statements
{
    /**
     * Statements that assign the parsed value of a property to a local variable.
     *
     * A missing optional property is null. A required property must be present, unless it has a default for null:
     * x-deserialize-default-on-null treats a missing value like null, which then yields that default. A present but
     * invalid value falls back to the property's default when the schema marks it tolerant.
     *
     * A null the peer wrote on a property that may be omitted and may be null is kept as JsonNull::VALUE, which is not
     * an omitted member. A required property that may be null must be present like any other, unless it has a default
     * for null: only its value may be null.
     */
    public static function parse(Property $p, string $ctx): string
    {
        $statements = self::read($p, $ctx);
        if ($p->keepsNull()) {
            $statements = self::kept($p, $statements);
        }
        if ($p->required && $p->nullable && !$p->defaultOnNull) {
            $statements = self::required($p, $ctx).$statements;
        }

        return $statements;
    }

    /**
     * The statements that read a property, of any kind, into a local variable. parse() wraps them afterwards.
     */
    private static function read(Property $p, string $ctx): string
    {
        $var = Names::localVariable($p);
        $t = $p->type;
        $opt = $p->optional();
        $key = var_export($p->json, true);
        $present = "\\array_key_exists({$key}, \$data)";
        $missing = 'new \\InvalidArgumentException('.var_export("{$ctx} is required.", true).')';
        $read = "(\$v = \$data[{$key}] ?? null)";
        $readBare = "\$v = \$data[{$key}] ?? null";

        if ($t instanceof MixedType) {
            if ($opt) {
                return "{$var} = \$data[{$key}] ?? null;";
            }

            return $p->defaultOnNull ? "{$var} = [];\nif (null !== {$read}) {\n    {$var} = \$data[{$key}];\n}" : "if (!{$present}) {\n    throw {$missing};\n}\n{$var} = \$data[{$key}];";
        }

        if ($t instanceof ScalarType || $t instanceof EnumType || $t instanceof ScalarUnionType) {
            $check = Types::checkExpr($t, '§');
            $fail = Types::failExpr("{$ctx} must be ".Types::expected($t).'.');
            if ($opt && $p->tolerant) {
                return "{$var} = ".Types::first($check, $readBare).' ? '.Types::valueExpr($t, '$v').' : null;';
            }
            if ($opt) {
                return "{$var} = null === {$read} ? null : (".str_replace('§', '$v', $check).' ? '.Types::valueExpr($t, '$v')." : {$fail});";
            }
            if ($p->tolerant) {
                Assert::fail($ctx, 'a tolerant required property without a default is not supported');
            }

            return "if (!{$present}) {\n    throw {$missing};\n}\n{$var} = ".Types::first($check, $readBare).' ? '.Types::valueExpr($t, '$v')." : {$fail};";
        }

        if ($t instanceof ClassType) {
            $call = "{$t->class}::fromArray(\$v)";
            $fail = Types::failExpr("{$ctx} must be an object.");
            if ($opt && $p->tolerant) {
                return "try {\n    {$var} = null === {$read} ? null : (\\is_array(\$v) ? {$call} : {$fail});\n} catch (\\InvalidArgumentException) {\n    {$var} = null;\n}";
            }
            if ($opt) {
                return "{$var} = null === {$read} ? null : (\\is_array(\$v) ? {$call} : {$fail});";
            }
            if ($p->tolerant) {
                Assert::fail($ctx, 'a tolerant required property without a default is not supported');
            }

            return "if (!{$present}) {\n    throw {$missing};\n}\n{$var} = \\is_array({$readBare}) ? {$call} : {$fail};";
        }

        if ($t instanceof ListType || $t instanceof PolyListType) {
            $isList = "\\is_array(\$v = \$data[{$key}] ?? null) && array_is_list(\$v)";
            $mustList = "if (!\\is_array(\$v) || !array_is_list(\$v)) {\n    throw new \\InvalidArgumentException('{$ctx} must be an array.');\n}";
            if ($t instanceof PolyListType) {
                if ($opt || $p->tolerant || $p->defaultOnNull) {
                    Assert::fail($ctx, 'an optional or tolerant alternatives list is not supported');
                }

                return "if (!{$present}) {\n    throw {$missing};\n}\n{$readBare};\n{$mustList}\n".self::polyList($t->classes, $var, "{$ctx} items");
            }
            $element = "{$var}[] = ".self::element($t->item, "{$ctx} items").';';
            if ($p->tolerant) {
                // x-deserialize-skip-invalid-items: invalid items are dropped instead of failing
                $element = "try {\n        {$element}\n    } catch (\\InvalidArgumentException) {\n        continue;\n    }";
            }
            $loop = "foreach (\$v as \$item) {\n    {$element}\n}";
            if ($p->tolerant) {
                // x-deserialize-default-on-error: an invalid array falls back to the empty list

                return $opt
                    ? "{$var} = null;\nif ({$isList}) {\n    {$var} = [];\n".Text::indent($loop)."\n}"
                    : "if (!{$present}) {\n    throw {$missing};\n}\n{$var} = [];\nif ({$isList}) {\n".Text::indent($loop)."\n}";
            }
            if ($opt && $p->defaultOnNull) {
                // x-deserialize-default-on-null: a present null counts as an empty list, while a missing key stays absent
                return "{$var} = null;\nif ({$present}) {\n    {$var} = [];\n    if (null !== {$read}) {\n".Text::indent(Text::indent($mustList))."\n".Text::indent(Text::indent("{$var} = [];\n{$loop}"))."\n    }\n}";
            }
            if ($opt) {
                return "{$var} = null;\nif (null !== {$read}) {\n".Text::indent($mustList)."\n".Text::indent("{$var} = [];\n{$loop}")."\n}";
            }
            // x-deserialize-default-on-null: a missing value counts as null, which yields the empty list
            if ($p->defaultOnNull) {
                return "{$var} = [];\nif (null !== {$read}) {\n".Text::indent($mustList)."\n".Text::indent($loop)."\n}";
            }

            return "if (!{$present}) {\n    throw {$missing};\n}\n{$readBare};\n{$mustList}\n{$var} = [];\n{$loop}";
        }

        if ($t instanceof MapType) {
            $mustObject = "if (!\\is_array(\$v)) {\n    throw new \\InvalidArgumentException('{$ctx} must be an object.');\n}";
            // a map of free-form values is taken as is; the values of any other map are parsed
            $mixed = $t->value instanceof MixedType;
            $value = self::element($t->value, "{$ctx} values");
            $body = $mixed ? "{$var} = \$v;" : "foreach (\$v as \$key => \$item) {\n    {$var}[(string) \$key] = {$value};\n}";
            $fill = $mixed ? $body : "{$var} = [];\n{$body}";
            if ($opt && $p->tolerant) {
                if ($mixed) {
                    return "{$var} = \\is_array({$readBare}) ? \$v : null;";
                }

                return "{$var} = null;\nif (\\is_array({$readBare})) {\n    try {\n".Text::indent(Text::indent($fill))."\n    } catch (\\InvalidArgumentException) {\n        {$var} = null;\n    }\n}";
            }
            if ($opt && $p->defaultOnNull) {
                // a present null counts as an empty map, while a missing key stays absent
                return "{$var} = null;\nif ({$present}) {\n    {$var} = [];\n    if (null !== {$read}) {\n".Text::indent(Text::indent($mustObject))."\n".Text::indent(Text::indent($body))."\n    }\n}";
            }
            // x-deserialize-default-on-null: a missing value counts as null, which yields the empty map
            if ($p->defaultOnNull) {
                return "{$var} = [];\nif (null !== {$read}) {\n".Text::indent($mustObject)."\n".Text::indent($body)."\n}";
            }
            if ($opt) {
                return "{$var} = null;\nif (null !== {$read}) {\n".Text::indent($mustObject)."\n".Text::indent($fill)."\n}";
            }
            if ($p->tolerant) {
                Assert::fail($ctx, 'a tolerant required property without a default is not supported');
            }

            return "if (!{$present}) {\n    throw {$missing};\n}\n{$readBare};\n{$mustObject}\n{$fill}";
        }

        return Assert::fail($ctx, 'unsupported property type');
    }

    /**
     * The statements with a null the peer wrote read as the marker instead: a single assignment keeps one line, the
     * others, which spread over several, get a block.
     */
    private static function kept(Property $p, string $statements): string
    {
        $key = var_export($p->json, true);
        $marker = "\\array_key_exists({$key}, \$data) && null === \$data[{$key}]";
        $var = Names::localVariable($p);
        if (preg_match('/^\$[A-Za-z]+ = (.+);$/s', $statements, $m) && !str_contains($m[1], "\n")) {
            return "{$var} = {$marker} ? JsonNull::VALUE : ({$m[1]});";
        }

        return "if ({$marker}) {\n    {$var} = JsonNull::VALUE;\n} else {\n".Text::indent($statements)."\n}";
    }

    /**
     * The statement that refuses a missing member: a required property that may be null must still be there.
     */
    private static function required(Property $p, string $ctx): string
    {
        return 'if (!\\array_key_exists('.var_export($p->json, true).", \$data)) {\n    throw new \\InvalidArgumentException(".var_export("{$ctx} is required.", true).");\n}\n";
    }

    /**
     * Expression that reads a list item or map value from $item.
     */
    private static function element(Type $t, string $ctx): string
    {
        if ($t instanceof MixedType) {
            return '$item';
        }
        if ($t instanceof ClassType) {
            return "\\is_array(\$item) ? {$t->class}::fromArray(\$item) : ".Types::failExpr("{$ctx} must be objects.");
        }
        if ($t instanceof ScalarType || $t instanceof EnumType || $t instanceof ScalarUnionType) {
            return Types::checkExpr($t, '$item').' ? '.Types::valueExpr($t, '$item').' : '.Types::failExpr("{$ctx} must be ".Types::expected($t).'.');
        }

        return Assert::fail($ctx, 'unsupported element type');
    }

    /**
     * Statements that fill a list of alternatives: each class is tried on the whole list in turn, so that every
     * item is parsed once by the first class whose shape fits the entire list.
     *
     * @param list<string> $classes
     */
    private static function polyList(array $classes, string $var, string $ctx): string
    {
        if (1 === \count($classes)) {
            return "{$var} = [];\nforeach (\$v as \$item) {\n    {$var}[] = ".self::element(new ObjectType($classes[0]), "{$ctx} items").";\n}";
        }
        $list = implode(', ', array_map(static fn (string $c): string => "{$c}::class", $classes));
        $item = "if (!\\is_array(\$item)) {\n    throw new \\InvalidArgumentException('{$ctx} must be objects.');\n}\n\$candidateValues[] = \$candidate::fromArray(\$item);";
        $try = "try {\n    foreach (\$v as \$item) {\n".Text::indent(Text::indent($item))."\n    }\n} catch (\\InvalidArgumentException) {\n    continue;\n}";
        $none = 'must be a list of '.implode(' or ', $classes).' objects.';

        return "{$var} = null;\nforeach ([{$list}] as \$candidate) {\n    \$candidateValues = [];\n\n".Text::indent($try)."\n    {$var} = \$candidateValues;\n\n    break;\n}\n\nif (null === {$var}) {\n    throw new \\InvalidArgumentException('{$ctx} {$none}');\n}";
    }

    private function __construct()
    {
    }
}
