<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\Generator\Support;

/**
 * Text as the generated files need it: docblocks, indentation, and what php-cs-fixer does to a docblock.
 *
 * @internal
 */
final class Text
{
    /**
     * @param list<string> $lines
     */
    public static function docblock(array $lines, string $indent = ''): string
    {
        $out = '/**';
        foreach ($lines as $line) {
            $out .= "\n{$indent} *".('' === $line ? '' : ' '.$line);
        }

        return $out."\n{$indent} */";
    }

    public static function indent(string $block): string
    {
        return implode("\n", array_map(static fn (string $line): string => '' === $line ? '' : '    '.$line, explode("\n", $block)));
    }

    public static function collapse(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', str_replace('*/', '*\\/', $text)));
    }

    /**
     * Mirrors the vertical alignment php-cs-fixer applies to `@param` tags.
     *
     * @param list<array{hint: string, var: string, desc: string}> $tags
     *
     * @return list<string>
     */
    public static function alignParams(array $tags): array
    {
        if ([] === $tags) {
            return [];
        }
        $hintMax = max(array_map(static fn (array $t): int => \strlen($t['hint']), $tags));
        $varMax = max(array_map(static fn (array $t): int => \strlen($t['var']), $tags));
        $lines = [];
        foreach ($tags as $t) {
            $hint = 0 === $hintMax ? '' : str_pad($t['hint'], $hintMax).' ';
            $lines[] = rtrim('@param '.$hint.$t['var'].str_repeat(' ', $varMax - \strlen($t['var']) + 1).$t['desc']);
        }

        return $lines;
    }

    /**
     * Mirrors `phpdoc_annotation_without_dot`: a single-sentence annotation description loses its full stop and starts lowercase.
     */
    public static function annotationDesc(string $desc): string
    {
        if (!preg_match('/[.。]\h*$/u', $desc) || preg_match('/[.。](?!\h*$)/u', $desc)) {
            return $desc;
        }
        $desc = rtrim((string) preg_replace('/(?<![.。])[.。]\h*$/', '', $desc));

        return (string) preg_replace_callback('/^\p{Lu}(?=\p{Ll}|\p{Zs})/u', static fn (array $m): string => mb_strtolower($m[0]), $desc);
    }

    /**
     * Mirrors `phpdoc_summary`: a summary ends in a full stop unless it already ends in sentence punctuation.
     */
    public static function summaryLine(string $summary): string
    {
        return $summary === rtrim($summary, '.:。!?¡¿！？') ? $summary.'.' : $summary;
    }

    /**
     * Appends the accumulated consecutive required entries to the terms of a serialisation expression.
     *
     * @param list<string> $terms
     * @param list<string> $entries
     *
     * @return list<string>
     */
    public static function flushTerms(array $terms, array &$entries): array
    {
        if ([] !== $entries) {
            $terms[] = '['.implode(', ', $entries).']';
            $entries = [];
        }

        return $terms;
    }

    private function __construct()
    {
    }
}
