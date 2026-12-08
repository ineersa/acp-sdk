<?php

/*
 * This file is part of ineersa/acp-sdk.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ineersa\AcpSdk\Tools\WireFixtures;

/**
 * The JSON literals of the schema crate's tests (agent-client-protocol-schema): those a statement types, with the
 * verdict the statement states, the params and result of every request_case! of the v1 tests, and the literals a
 * v1 test dispatches by method, inline or through a variable it binds them to first. A file gated to v2 as a whole
 * and the items gated to it are not read. A literal with Rust inside it, and one in production code, is left out.
 *
 * @internal
 */
final class RustTests
{
    public const string CRATE = 'agent-client-protocol-schema';

    /** How a statement types a literal: by a turbofish, or by the let it is assigned to. */
    private const array TYPED = [
        '/from_value::<\s*([A-Za-z0-9_]+)\s*>\s*\(\s*$/',
        '/let\s+(?:mut\s+)?[A-Za-z0-9_]+\s*:\s*([A-Za-z0-9_]+)\s*=\s*serde_json::from_value\s*\(\s*$/',
    ];

    private const array REFUSES = ['.is_err()', '.unwrap_err()', '.expect_err('];

    private const array ACCEPTS = ['.unwrap()', '.expect('];

    private const string CASE = '/request_case!\(\s*\w+\s*,\s*\w+\s*,\s*(\w+)\s*=>\s*(\w+)\s*,\s*"[^"]+"\s*,\s*json!\(/';

    /** How a test dispatches a literal by a method written out: the params borrowed and a result owned, as upstream's two APIs take them; a literal written in the call, or a variable it is bound to first. */
    private const string BY_METHOD = '/(?|from_method_and_params\(\s*"([^"]+)"\s*,\s*&\s*(?:json!\(|(\w+)\s*[,)])|from_method_and_result\(\s*"([^"]+)"\s*,\s*(?!&)(?:json!\(|(\w+)\s*(?:\.\s*clone\(\)\s*)?[,)]))/';

    private const string V2_FILE = '/^#!\[cfg\(feature = "unstable_protocol_v2"\)\]/m';

    /**
     * @param array<string, list<string>> $byMethod the definitions that carry a method, by method
     *
     * @return list<array<string, mixed>>
     */
    public static function entries(string $tree, array $byMethod): array
    {
        $entries = [];
        $root = $tree.'/'.self::CRATE.'/';
        foreach ([...glob($root.'src/v1/*.rs') ?: [], $root.'src/rpc.rs', ...glob($root.'tests/*.rs') ?: []] as $path) {
            $file = self::CRATE.'/'.substr($path, \strlen($root));
            $text = (string) file_get_contents($path);
            if (1 === preg_match(self::V2_FILE, $text)) {
                // Said, so that a file gated as a whole does not look like one that holds no example.
                echo "{$file} is gated to v2 as a whole: not read.\n";

                continue;
            }
            $text = self::v1($text, $file);
            $testsAt = str_starts_with($file, self::CRATE.'/tests/') ? 0 : strpos($text, '#[cfg(test)]');

            $uses = [];
            preg_match_all(self::CASE, $text, $cases, \PREG_OFFSET_CAPTURE);
            foreach ($cases[0] as $i => [$head, $at]) {
                $first = $at + \strlen($head) - 6;
                $second = (int) strpos($text, 'json!(', self::argument($text, $first + 6)[1] + 1);
                $uses[$first] = [$cases[1][$i][0], 'params', 'accepts'];
                $uses[$second] = [$cases[2][$i][0], 'result', 'accepts'];
            }
            preg_match_all(self::BY_METHOD, $text, $calls, \PREG_OFFSET_CAPTURE);
            // A call in a form this does not read would be a fixture silently left out.
            preg_match_all('/from_method_and_(?:params|result)\(\s*"[^"]+"/', $text, $dispatched, \PREG_OFFSET_CAPTURE);
            foreach ($dispatched[0] as [$head, $at]) {
                if (!\in_array($at, array_column($calls[0], 1), true)) {
                    throw new \RuntimeException("{$file}:".(substr_count(substr($text, 0, $at), "\n") + 1).": dispatches by a method written out in a form this tool does not read: {$head}; read it again.");
                }
            }
            foreach ($calls[0] as $i => [$head, $at]) {
                // A literal the test bound to a variable first is dispatched by method too; its verdict stands at the call.
                $bound = $calls[2][$i][0];
                $let = '' === $bound ? $at : strrpos(substr($text, 0, $at), 'let '.$bound.' = json!(');
                if (false === $let) {
                    throw new \RuntimeException("{$file}:".(substr_count(substr($text, 0, $at), "\n") + 1).": dispatches the variable {$bound}, which is not bound as this tool follows; read it again.");
                }
                $offset = '' === $bound ? $at + \strlen($head) - 6 : $let + \strlen('let '.$bound.' = ');
                $names = $byMethod[$calls[1][$i][0]] ?? [];
                $isResult = str_contains($head, 'from_method_and_result');
                $fits = array_values(array_filter($names, static fn (string $name): bool => str_ends_with($name, 'Response') === $isResult));
                $uses[$offset] = [$fits[0] ?? null, $isResult ? 'result' : 'params', self::stated($text, '' === $bound ? $offset : $at)];
            }

            foreach (self::literals($text) as [$offset, $body, $end]) {
                $use = $uses[$offset] ?? null;
                $type = $use[0] ?? self::typed($text, $offset);
                $json = null === $type || (null === $use && (false === $testsAt || $offset < $testsAt)) ? null : self::pure($body);
                if (null === $json) {
                    continue;
                }
                $before = substr($text, 0, $offset);
                preg_match_all('/^\s*(?:pub\s+)?(?:async\s+)?fn\s+([A-Za-z0-9_]+)/m', $before, $functions);
                $entries[] = ['group' => null === $use ? 'rust' : 'dispatch', 'definition' => $type, 'pointer' => null, 'role' => $use[1] ?? 'instance',
                    'json' => $json, 'upstream' => $use[2] ?? self::verdict($text, $end), 'asserted' => true, 'reason' => null,
                    'source' => ['file' => $file, 'line' => substr_count($before, "\n") + 1, 'test' => $functions[1][\count($functions[1]) - 1] ?? null]];
            }
        }

        return $entries;
    }

    /**
     * What of a file's text is v1. Nothing from `mod v2 {` on is, nor is an item under the v2 feature's cfg attribute:
     * one of a single line, or one with a block, which closes where its attributes are indented. The lines are kept,
     * empty, for the ones after them to keep their numbers. What is left must not name the feature or the v2 module:
     * a form this does not know is refused, not read as v1.
     *
     * @throws \RuntimeException
     */
    private static function v1(string $text, string $file): string
    {
        $lines = explode("\n", substr($text, 0, strpos($text, 'mod v2 {') ?: \strlen($text)));
        for ($i = 0, $n = \count($lines); $i < $n; ++$i) {
            if (1 !== preg_match('/^(\s*)#\[cfg\(feature = "unstable_protocol_v2"\)\]/', $lines[$i], $attribute)) {
                continue;
            }
            $end = $i;
            while (str_starts_with($lines[$end + 1] ?? '', $attribute[1].'#[')) {
                ++$end;
            }
            while (isset($lines[$end + 1]) && 1 !== preg_match('/[{};]\s*$/', $lines[$end + 1])) {
                ++$end;
            }
            if (1 === preg_match('/\{\s*$/', $lines[$end + 1] ?? '')) {
                while (isset($lines[$end + 1]) && 1 !== preg_match('/^'.preg_quote($attribute[1], '/').'\}/', $lines[$end + 1])) {
                    ++$end;
                }
            }
            for ($k = $i; $k <= $end + 1 && isset($lines[$k]); ++$k) {
                $lines[$k] = '';
            }
            $i = $end + 1;
        }
        $text = implode("\n", $lines);
        if (preg_match('/unstable_protocol_v2|\b(?:crate::)?v2::/', $text, $named, \PREG_OFFSET_CAPTURE)) {
            throw new \RuntimeException("{$file}:".(substr_count(substr($text, 0, $named[0][1]), "\n") + 1).': names the v2 feature or module where nothing of this tool skips it; read it again.');
        }

        return $text;
    }

    /**
     * Every json!(...) of a text: where it starts, what is between its parentheses, and where it ends.
     *
     * @return list<array{int, string, int}>
     */
    private static function literals(string $text): array
    {
        $literals = [];
        preg_match_all('/\bjson!\(/', $text, $matches, \PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$head, $at]) {
            [$body, $end] = self::argument($text, $at + \strlen($head));
            $literals[] = [$at, $body, $end];
        }

        return $literals;
    }

    /**
     * What is between the parentheses a text opens at a position, and where they close.
     *
     * @return array{string, int}
     */
    private static function argument(string $text, int $start): array
    {
        $depth = 1;
        $quoted = false;
        for ($i = $start, $length = \strlen($text); $i < $length && 0 < $depth; ++$i) {
            if ('"' === $text[$i] && '\\' !== $text[$i - 1]) {
                $quoted = !$quoted;
            } elseif (!$quoted) {
                $depth += '(' === $text[$i] ? 1 : (')' === $text[$i] ? -1 : 0);
            }
        }

        return [substr($text, $start, $i - 1 - $start), $i - 1];
    }

    /** @return string|null the literal as JSON, or null when it is not JSON as written */
    private static function pure(string $body): ?string
    {
        json_decode($body);
        if (str_starts_with(ltrim($body), 'r') || \JSON_ERROR_NONE !== json_last_error()) {
            return null;
        }

        return json_encode(json_decode($body), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
    }

    private static function typed(string $text, int $offset): ?string
    {
        $before = preg_replace('/serde_json::\s*$/', '', substr($text, 0, $offset)) ?? substr($text, 0, $offset);
        $cut = 1 + (int) max((int) strrpos($before, ';'), (int) strrpos($before, '{'), (int) strrpos($before, '}'));
        foreach (self::TYPED as $pattern) {
            if (preg_match($pattern, rtrim(str_contains($pattern, 'let') ? $before : substr($before, $cut)), $typed)) {
                return $typed[1];
            }
        }

        return null;
    }

    /** What the statement says the test expects of a literal: that it deserializes, or that it is refused. */
    private static function verdict(string $text, int $end): ?string
    {
        $tail = ltrim((string) preg_replace('/^(?:,\s*\))+/', '', substr($text, $end + 1)), ") \n\r\t");
        foreach (self::REFUSES as $refuses) {
            if (str_starts_with($tail, $refuses)) {
                return 'refuses';
            }
        }
        foreach (self::ACCEPTS as $accepts) {
            if (str_starts_with($tail, $accepts)) {
                return 'accepts';
            }
        }

        return null;
    }

    private static function stated(string $text, int $offset): ?string
    {
        $statement = substr($text, $offset, (int) strpos($text, ';', $offset) - $offset);

        return str_contains($statement, 'Err(') || str_contains($statement, '.is_err()') ? 'refuses' : (str_contains($statement, '.unwrap()') ? 'accepts' : null);
    }

    private function __construct()
    {
    }
}
