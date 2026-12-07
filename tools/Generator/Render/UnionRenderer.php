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
        $doc[] = null === $disc
            ? "Untagged union. Use fromArray() to build the first variant that accepts the data; data matching no variant is kept verbatim in a `{$unknown}` instance."
            : "Tagged union. Use fromArray() to build the variant selected by the `{$disc}` property; data matching no variant is kept verbatim in a `{$unknown}` instance.";
        $doc[] = '';
        $doc[] = \sprintf(Renderer::NOTICE, $model->tag);

        $membersCode = [];
        foreach ($union->consts as $const => $value) {
            $membersCode[] = "public const string {$const} = ".var_export($value, true).';';
        }

        $classes = static fn (array $list): array => array_values(array_map(static fn (UnionMember $m): string => "{$name}\\{$m->variant}", $list));
        $tagged = array_values(array_filter($members, static fn (UnionMember $m): bool => UnionMember::TAGGED === $m->kind));
        $wildcards = array_values(array_filter($members, static fn (UnionMember $m): bool => UnionMember::WILDCARD === $m->kind));
        $untagged = array_values(array_filter($members, static fn (UnionMember $m): bool => UnionMember::UNTAGGED === $m->kind));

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
                    $lines[] = "if (null !== \$tag) {\n".Text::indent(self::tryCandidates($classes($wildcards), $unknown))."\n}";
                }
                if ([] !== $untagged) {
                    // untagged members are the fallback for data without the discriminator
                    $lines[] = [] === $wildcards ? "if (null === \$tag) {\n".Text::indent(self::tryCandidates($classes($untagged), $unknown))."\n}" : self::tryCandidates($classes($untagged), $unknown);
                }
                if ([] === $wildcards || [] === $untagged) {
                    $lines[] = "return new {$unknown}(\$data);";
                }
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
