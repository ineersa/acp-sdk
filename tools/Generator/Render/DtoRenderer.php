<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator\Render;

use Ineersa\AcpSdk\Tools\Generator\Model;
use Ineersa\AcpSdk\Tools\Generator\Model\Names;
use Ineersa\AcpSdk\Tools\Generator\Model\Property;
use Ineersa\AcpSdk\Tools\Generator\Support\Assert;
use Ineersa\AcpSdk\Tools\Generator\Support\Text;

/**
 * Renders a DTO: an object, or a variant of a union.
 *
 * @internal
 */
final class DtoRenderer
{
    /**
     * @param list<Property>                             $props
     * @param array<string, string>                      $consts
     * @param array{0: string|null, 1: string|null}|null $tag          the discriminator property and the tag value, for a tagged variant
     * @param string|null                                $owner        the union the variant belongs to, when it is not a tagged one
     * @param list<list<string>>                         $requirements what it takes for at least one alternative folded in to hold: one list of JSON names per way (Model::requirementsOf)
     */
    public static function render(string $name, array $props, string $description, array $consts, ?string $extends, ?array $tag, Model $model, ?string $owner = null, bool $additional = false, array $requirements = []): string
    {
        $order = Types::orderedProps($props);
        $owner ??= $name;
        if ($additional) {
            // the member holding the extension data must not shadow a property of the variant
            foreach ($order as $p) {
                if ('additional' === $p->name) {
                    Assert::fail($name, "property {$p->json} collides with the kept extension data");
                }
            }
        }
        $doc = [];
        if ('' !== $description) {
            $doc[] = Text::summaryLine(Text::collapse($description));
            $doc[] = '';
        }
        if (null !== $tag) {
            $doc[] = "Variant of the `{$tag[0]}` tagged union (`{$tag[1]}`).";
            $doc[] = '';
        }
        $alternative = self::alternativeCheck($requirements, $order, $owner);
        if (null !== $alternative) {
            $doc[] = $alternative[0];
            $doc[] = '';
        }
        $doc[] = \sprintf(Renderer::NOTICE, $model->tag);

        $members = [];
        foreach ($consts as $const => $value) {
            $members[] = "public const string {$const} = ".var_export($value, true).';';
        }

        if ([] !== $order || $additional) {
            $params = [];
            $tags = [];
            foreach ($order as $p) {
                $params[] = '    public readonly '.Types::nativeType($p).' $'.$p->name.($p->omittable() ? ' = null' : '');
                $paramTag = Types::paramTag($p);
                if (null !== $paramTag) {
                    $tags[] = $paramTag;
                }
            }
            if ($additional) {
                // extension data of an open variant: properties outside the schema, kept verbatim
                $params[] = '    public readonly array $additional = []';
                $tags[] = ['hint' => 'array<string, mixed>', 'var' => '$additional', 'desc' => 'Properties outside this variant\'s schema, kept verbatim'];
            }
            $members[] = ([] !== $tags ? Text::docblock(Text::alignParams($tags))."\n" : '')."public function __construct(\n".implode(",\n", $params).",\n) {\n}";
        }
        if (null !== $wasNull = self::wasNull($order)) {
            $members[] = $wasNull;
        }

        $parse = [];
        foreach ($order as $p) {
            $parse[] = Text::indent(Statements::parse($p, "{$owner}.{$p->json}"));
        }
        if ($additional) {
            // extension data of an open variant: every key outside the variant's own properties
            $keys = '['.implode(', ', array_map(static fn (Property $p): string => var_export($p->json, true), $order)).']';
            $parse[] = Text::indent("\$additional = array_diff_key(\$data, array_flip({$keys}));");
        }
        if (null !== $alternative) {
            $parse[] = Text::indent($alternative[1]);
        }
        $args = implode(', ', array_map(Names::localVariable(...), $order)).($additional ? ', $additional' : '');
        $body = [] === $parse ? '    return new self();' : implode("\n", $parse)."\n\n    return new self({$args});";
        $members[] = "/**\n * @param array<string, mixed> \$data\n */\npublic static function fromArray(array \$data): self\n{\n{$body}\n}";

        $terms = [];
        $required = [];
        if (null !== $tag) {
            $required[] = var_export($tag[0], true).' => '.var_export($tag[1], true);
        }
        foreach ($order as $p) {
            $value = Types::serializeExpr($p->type, '$this->'.$p->name, $model);
            if ($p->keepsNull()) {
                // the marker goes out as the null the peer wrote
                $value = "(\$this->{$p->name} instanceof JsonNull ? null : {$value})";
            }
            $entry = var_export($p->json, true).' => '.$value;
            if (!$p->omittable()) {
                $required[] = $entry;

                continue;
            }
            $terms = Text::flushTerms($terms, $required);
            $terms[] = "(null !== \$this->{$p->name} ? [{$entry}] : [])";
        }
        $terms = Text::flushTerms($terms, $required);
        if ([] === $terms && !$additional) {
            // an object without properties must serialize as {} rather than []
            $members[] = "public function jsonSerialize(): \\stdClass\n{\n    return new \\stdClass();\n}";

            return Text::docblock($doc)."\nfinal class {$name}".(null !== $extends ? " extends {$extends}" : ' implements \\JsonSerializable')."\n{\n".Text::indent(implode("\n\n", $members))."\n}\n";
        }
        $expression = [] === $terms ? '$this->additional' : implode("\n        + ", $terms).($additional ? "\n        + \$this->additional" : '');
        // a lone optional term needs no parentheses around its ternary
        if (1 === \count($terms) && [] === $required && !$additional && str_starts_with($expression, '(')) {
            $expression = substr($expression, 1, -1);
        }
        if (null === $tag && [] === array_filter($order, static fn (Property $p): bool => !$p->omittable())) {
            // without a required property the result may be empty, and an empty object must serialize as {} rather than []
            $members[] = "/**\n * @return array<string, mixed>|\\stdClass\n */\npublic function jsonSerialize(): array|\\stdClass\n{\n    \$data = {$expression};\n\n    return [] === \$data ? new \\stdClass() : \$data;\n}";
        } else {
            $members[] = "/**\n * @return array<string, mixed>\n */\npublic function jsonSerialize(): array\n{\n    return {$expression};\n}";
        }

        return Text::docblock($doc)."\nfinal class {$name}".(null !== $extends ? " extends {$extends}" : ' implements \\JsonSerializable')."\n{\n".Text::indent(implode("\n\n", $members))."\n}\n";
    }

    /**
     * The check that at least one alternative folded in holds, for a class whose alternatives do not all always hold:
     * the sentence that says which members, and the code that refuses when none of the ways is complete. Null when a
     * way always holds, since every object is then valid.
     *
     * A member that may be omitted is absent when the reader made it null: a key that is missing, or a null written
     * on a member that cannot be null, which the schema refuses as well. A member the class always has is never absent.
     *
     * @param list<list<string>> $requirements one list of JSON names per way, the members that must then all be there
     * @param list<Property>     $props
     *
     * @return array{string, string}|null
     */
    private static function alternativeCheck(array $requirements, array $props, string $ctx): ?array
    {
        if ([] === $requirements) {
            return null;
        }

        $variable = [];
        foreach ($props as $p) {
            if ($p->omittable()) {
                $variable[$p->json] = Names::localVariable($p);
            }
        }
        $absent = [];
        $missing = [];
        foreach ($requirements as $way) {
            $wayAbsent = [];
            $wayMissing = [];
            foreach ($way as $json) {
                if (isset($variable[$json])) {
                    $wayAbsent[] = 'null === '.$variable[$json];
                    $wayMissing[] = 'a '.$json;
                }
            }
            if ([] === $wayAbsent) {
                return null;
            }
            $absent[] = 1 === \count($wayAbsent) ? $wayAbsent[0] : '('.implode(' || ', $wayAbsent).')';
            $missing[] = implode(' and ', $wayMissing);
        }

        return [
            'At least one of the alternatives folded in must hold: '.implode(' or ', $missing).' must be there.',
            'if ('.implode(' && ', $absent).") {\n    throw new \\InvalidArgumentException(".var_export("{$ctx} needs ".implode(' or ', $missing).'.', true).");\n}",
        ];
    }

    /**
     * The method that tells a null the peer wrote from an omitted member, for a class with a property that may be
     * null; null for the others.
     *
     * @param list<Property> $props
     */
    private static function wasNull(array $props): ?string
    {
        // by the kind of the property, in the order of the first property of each kind: a member that may be omitted
        // holds the marker when the peer wrote null; a member that is always written holds the null itself
        $kinds = [];
        foreach ($props as $p) {
            if ($p->keepsNull()) {
                $kinds['$this->{$property} instanceof JsonNull'][] = var_export($p->name, true);
            } elseif ($p->required && $p->nullable) {
                $kinds['null === $this->{$property}'][] = var_export($p->name, true);
            }
        }
        if ([] === $kinds) {
            return null;
        }
        $arms = [];
        foreach ($kinds as $expression => $names) {
            $arms[] = '        '.implode(', ', $names)." => {$expression},";
        }
        $arms[] = "        default => throw new \\InvalidArgumentException(\$property.' is not a nullable property of '.self::class.'.'),";

        return "/**\n * Whether the property came as an explicit null, which jsonSerialize() writes as null again.\n *\n * The same as comparing the property with `JsonNull::VALUE`, for a property that may be omitted.\n *\n * @throws \\InvalidArgumentException when the property is not one of this class's nullable ones\n */\npublic function wasNull(string \$property): bool\n{\n    return match (\$property) {\n".implode("\n", $arms)."\n    };\n}";
    }

    private function __construct()
    {
    }
}
