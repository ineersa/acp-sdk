<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator\Render;

use Ineersa\AcpSdk\Tools\Generator\Model;
use Ineersa\AcpSdk\Tools\Generator\Model\UnionDefinition;
use Ineersa\AcpSdk\Tools\Generator\Model\UnionMember;
use Ineersa\AcpSdk\Tools\Generator\Support\Text;

/**
 * Renders a union: its abstract base class and the class that keeps data matching no variant.
 *
 * @internal
 */
final class UnionRenderer
{
    /**
     * @param list<UnionMember> $members
     */
    public static function renderBase(string $name, UnionDefinition $union, array $members, Model $model): string
    {
        $disc = $union->discriminator;
        $unknown = "{$name}\\Unknown{$name}";
        $description = $union->description;
        $doc = [];
        if ('' !== $description) {
            $doc[] = Text::summaryLine(Text::collapse($description));
            $doc[] = '';
        }
        $classes = static fn (array $list): array => array_values(array_map(static fn (UnionMember $m): string => "{$name}\\{$m->variant}", $list));
        $tagged = array_values(array_filter($members, static fn (UnionMember $m): bool => UnionMember::TAGGED === $m->kind));
        $wildcards = array_values(array_filter($members, static fn (UnionMember $m): bool => UnionMember::WILDCARD === $m->kind));
        $untagged = array_values(array_filter($members, static fn (UnionMember $m): bool => UnionMember::UNTAGGED === $m->kind));

        $kept = "Data matching no variant is kept verbatim in a `{$unknown}` instance.";
        $claims = "a value of it that is a string and that no variant knows is read by the variant that takes any tag, and its refusal is the union's";
        $doc[] = match (true) {
            null === $disc => "Untagged union. Use fromArray() to build the first variant that accepts the data; data matching no variant is kept verbatim in a `{$unknown}` instance.",
            [] !== $wildcards && [] !== $untagged => "Tagged union. Use fromArray() to build the variant selected by the `{$disc}` property; {$claims}; a value without one, or with one that is not a string, goes to the first variant without a tag that accepts it, and is kept verbatim in a `{$unknown}` instance when none of them does.",
            [] !== $wildcards => "Tagged union. Use fromArray() to build the variant selected by the `{$disc}` property; {$claims}. A value without a tag, or with one that is not a string, is kept verbatim in a `{$unknown}` instance.",
            [] !== $untagged => "Tagged union. Use fromArray() to build the variant selected by the `{$disc}` property; a value without one, or with one no variant knows, goes to the first variant without a tag that accepts it. {$kept}",
            default => "Tagged union. Use fromArray() to build the variant selected by the `{$disc}` property; data matching no variant is kept verbatim in a `{$unknown}` instance.",
        };
        $doc[] = '';
        $doc[] = \sprintf(Renderer::NOTICE, $model->tag);

        $membersCode = [];
        foreach ($union->consts as $const => $value) {
            $membersCode[] = "public const string {$const} = ".var_export($value, true).';';
        }

        $lines = [];
        if (null === $disc) {
            $lines[] = self::tryCandidates($classes($members), $unknown);
        } else {
            $lines[] = '$tag = $data['.var_export($disc, true).'] ?? null;';
            if ([] === $wildcards && [] === $untagged) {
                $arms = [];
                foreach ($tagged as $m) {
                    $arms[] = '    '.var_export($m->tag, true)." => {$name}\\{$m->variant}::fromArray(\$data),";
                }
                $lines[] = "return match (\$tag) {\n".implode("\n", $arms)."\n    default => new {$unknown}(\$data),\n};";
            } else {
                $arms = [];
                foreach ($tagged as $m) {
                    $arms[] = '    '.var_export($m->tag, true)." => {$name}\\{$m->variant}::class,";
                }
                $lines[] = "\$variant = match (\$tag) {\n".implode("\n", $arms)."\n    default => null,\n};";
                $lines[] = "if (null !== \$variant) {\n    return \$variant::fromArray(\$data);\n}";
                if ([] !== $wildcards) {
                    // a tag that is a string and that no tagged member knows is the wildcard's, and its reading is the union's
                    $lines[] = "if (\\is_string(\$tag)) {\n".Text::indent(self::claimed($classes($wildcards)))."\n}";
                }
                if ([] !== $untagged) {
                    // without a tag, or with one no member claims, the members without a tag are tried in the order of the schema
                    $lines[] = self::tried($classes($untagged));
                }
                $lines[] = "return new {$unknown}(\$data);";
            }
        }
        $membersCode[] = "/**\n * @param array<string, mixed> \$data\n */\npublic static function fromArray(array \$data): self\n{\n".Text::indent(implode("\n\n", $lines))."\n}";

        return Text::docblock($doc)."\nabstract class {$name} implements \\JsonSerializable\n{\n".Text::indent(implode("\n\n", $membersCode))."\n}\n";
    }

    /**
     * @param list<string> $candidates
     */
    private static function tryCandidates(array $candidates, string $unknown): string
    {
        if (1 === \count($candidates)) {
            return "try {\n    return {$candidates[0]}::fromArray(\$data);\n} catch (\\InvalidArgumentException) {\n    return new {$unknown}(\$data);\n}";
        }

        $list = implode(', ', array_map(static fn (string $c): string => "{$c}::class", $candidates));

        return "foreach ([{$list}] as \$candidate) {\n    try {\n        return \$candidate::fromArray(\$data);\n    } catch (\\InvalidArgumentException) {\n        continue;\n    }\n}\n\nreturn new {$unknown}(\$data);";
    }

    /**
     * The member that claims the data by its tag reads it, and its refusal is the union's. Of several, each but the
     * last is tried and passed over, and the last one's reading is the union's.
     *
     * @param list<string> $candidates
     */
    private static function claimed(array $candidates): string
    {
        $last = $candidates[\count($candidates) - 1];
        if (1 === \count($candidates)) {
            return "return {$last}::fromArray(\$data);";
        }
        $list = implode(', ', array_map(static fn (string $c): string => "{$c}::class", \array_slice($candidates, 0, -1)));

        return "foreach ([{$list}] as \$candidate) {\n    try {\n        return \$candidate::fromArray(\$data);\n    } catch (\\InvalidArgumentException) {\n        continue;\n    }\n}\n\nreturn {$last}::fromArray(\$data);";
    }

    /**
     * Each member without a tag reads the data in turn; when none of them can, the data is kept as it came.
     *
     * @param list<string> $candidates
     */
    private static function tried(array $candidates): string
    {
        if (1 === \count($candidates)) {
            return "try {\n    return {$candidates[0]}::fromArray(\$data);\n} catch (\\InvalidArgumentException) {\n    // the data is kept as it came\n}";
        }
        $list = implode(', ', array_map(static fn (string $c): string => "{$c}::class", $candidates));

        return "foreach ([{$list}] as \$candidate) {\n    try {\n        return \$candidate::fromArray(\$data);\n    } catch (\\InvalidArgumentException) {\n        continue;\n    }\n}";
    }

    public static function renderUnknown(string $name, string $tag): string
    {
        $doc = [
            Text::summaryLine("Data that matches no variant of {$name}, for instance a newer peer's unknown tag value. It is kept verbatim so it can be inspected or forwarded."),
            '',
            \sprintf(Renderer::NOTICE, $tag),
        ];
        $members = [
            "/**\n * @param array<string, mixed> \$data\n */\npublic function __construct(\n    public readonly array \$data,\n) {\n}",
            "/**\n * @param array<string, mixed> \$data\n */\npublic static function fromArray(array \$data): self\n{\n    return new self(\$data);\n}",
            "/**\n * @return array<string, mixed>\n */\npublic function jsonSerialize(): array\n{\n    return \$this->data;\n}",
        ];

        return Text::docblock($doc)."\nfinal class Unknown{$name} extends {$name}\n{\n".Text::indent(implode("\n\n", $members))."\n}\n";
    }

    private function __construct()
    {
    }
}
